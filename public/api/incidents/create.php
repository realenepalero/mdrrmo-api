<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Inserts an emergency report into public.emergency_incidents.
 * Creates the required PostGIS geom value from longitude/latitude.
 */

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://mdrrmo-constituents-ltpt.hatchable.site',
    'https://mdrrmo-constituents-portal.onrender.com',
    'http://localhost',
    'http://127.0.0.1',
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
} else {
    header('Access-Control-Allow-Origin: https://mdrrmo-constituents-ltpt.hatchable.site');
}

header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.',
    ]);
}

try {
    // Fixed: use __DIR__ (double underscores), not _DIR_
    require_once __DIR__ . '/../../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // The existing frontend submits FormData.
    $emergencyType = trim((string)($_POST['emergency_type'] ?? ''));
    $description   = trim((string)($_POST['description'] ?? ''));
    $personsRaw    = $_POST['persons_affected'] ?? null;
    $latitudeRaw   = $_POST['latitude'] ?? null;
    $longitudeRaw  = $_POST['longitude'] ?? null;
    $accuracyRaw   = $_POST['gps_accuracy'] ?? null;

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other',
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.',
        ]);
    }

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.',
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.',
        ]);
    }

    if (
        $personsRaw === null ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.',
        ]);
    }

    if (!is_numeric($latitudeRaw) || !is_numeric($longitudeRaw)) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.',
        ]);
    }

    $latitude        = (float)$latitudeRaw;
    $longitude       = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.',
        ]);
    }

    $accuracy = null;
    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.',
            ]);
        }
        $accuracy = (float)$accuracyRaw;
    }

    // Optional photo validation and persistence as a data URI in the existing photo_path column.
    $photoDataUri = null;
    if (
        isset($_FILES['photo']) &&
        (int)$_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE
    ) {
        if ((int)$_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.',
            ]);
        }

        if ((int)$_FILES['photo']['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.',
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($_FILES['photo']['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif',
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.',
            ]);
        }

        $photoBytes = file_get_contents($_FILES['photo']['tmp_name']);
        if ($photoBytes === false) {
            respond(422, [
                'success' => false,
                'message' => 'The uploaded photo could not be read.',
            ]);
        }
        $photoDataUri = 'data:' . $mime . ';base64,' . base64_encode($photoBytes);
    }

    $pdo = getDatabaseConnection();

    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            photo_path,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            :photo_path,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':emergency_type'   => $emergencyType,
        ':latitude'         => $latitude,
        ':longitude'        => $longitude,
        ':gps_accuracy'     => $accuracy,
        ':geom_longitude'   => $longitude,
        ':geom_latitude'    => $latitude,
        ':description'      => $description,
        ':persons_affected' => $personsAffected,
        ':photo_path'       => $photoDataUri,
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    respond(201, [
        'success'     => true,
        'message'     => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at'],
    ]);
} catch (Throwable $e) {
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.',
    ]);
}
