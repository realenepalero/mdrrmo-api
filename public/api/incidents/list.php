<?php
declare(strict_types=1);

/**
 * MDRRMO Command Center - Protected Incident List API
 * GET /api/incidents/list.php
 *
 * Required Render environment variable:
 * COMMAND_CENTER_API_KEY
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$allowedOrigin = 'https://mdrrmo-command-7kbc.hatchable.site';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type');

function incidentListResponse(int $status, array $payload): never
{
    http_response_code($status);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Handle CORS preflight requests.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    if ($origin !== '' && $origin !== $allowedOrigin) {
        incidentListResponse(403, [
            'success' => false,
            'message' => 'Origin not allowed.'
        ]);
    }

    http_response_code(204);
    exit;
}

// Allow GET requests only.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    incidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

// Read the secret key from Render environment variables.
$expectedKey = getenv('COMMAND_CENTER_API_KEY');

if ($expectedKey === false || $expectedKey === '') {
    error_log('MDRRMO: COMMAND_CENTER_API_KEY is not configured.');

    incidentListResponse(503, [
        'success' => false,
        'message' => 'Command Center report access is not configured.'
    ]);
}

// Validate the Authorization Bearer token.
$headers = function_exists('getallheaders')
    ? getallheaders()
    : [];

$authorization = $headers['Authorization']
    ?? $headers['authorization']
    ?? $_SERVER['HTTP_AUTHORIZATION']
    ?? '';

if (
    !is_string($authorization) ||
    !preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $matches) ||
    !hash_equals($expectedKey, trim($matches[1]))
) {
    incidentListResponse(401, [
        'success' => false,
        'message' => 'Unauthorized.'
    ]);
}

try {
    // Load the database connection helper.
    $databaseFile = dirname(__DIR__, 3) . '/src/db_connection.php';

    if (!is_file($databaseFile) || !is_readable($databaseFile)) {
        throw new RuntimeException(
            'Database connection helper is unavailable.'
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection function is unavailable.'
        );
    }

    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection.'
        );
    }

    // Retrieve emergency incident records.
    $sql = '
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            photo_path,
            status,
            reported_at
        FROM public.emergency_incidents
        WHERE 1 = 1
    ';

    $params = [];

    // Optional status filter.
    if (
        isset($_GET['status']) &&
        trim((string) $_GET['status']) !== ''
    ) {
        $sql .= ' AND LOWER(status) = LOWER(:status)';
        $params['status'] = trim((string) $_GET['status']);
    }

    // Optional emergency type filter.
    if (
        isset($_GET['type']) &&
        trim((string) $_GET['type']) !== ''
    ) {
        $sql .= ' AND LOWER(emergency_type) = LOWER(:type)';
        $params['type'] = trim((string) $_GET['type']);
    }

    // Limit results to a maximum of 500.
    $requestedLimit = filter_input(
        INPUT_GET,
        'limit',
        FILTER_VALIDATE_INT
    );

    if ($requestedLimit === false || $requestedLimit === null) {
        $requestedLimit = 100;
    }

    $limit = max(1, min(500, $requestedLimit));

    $sql .= '
        ORDER BY reported_at DESC NULLS LAST, incident_id DESC
        LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Convert numeric database values into JSON numbers.
    foreach ($incidents as &$incident) {
        $incident['incident_id'] = (int) $incident['incident_id'];

        if ($incident['persons_affected'] !== null) {
            $incident['persons_affected'] =
                (int) $incident['persons_affected'];
        }

        foreach (
            ['latitude', 'longitude', 'gps_accuracy'] as $field
        ) {
            if (
                $incident[$field] !== null &&
                is_numeric($incident[$field])
            ) {
                $incident[$field] = (float) $incident[$field];
            }
        }
    }

    unset($incident);

    // Successful response.
    incidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count' => count($incidents),
        'data' => $incidents
    ]);

} catch (Throwable $e) {
    error_log(
        'MDRRMO incident list API error: ' . $e->getMessage()
    );

    incidentListResponse(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
