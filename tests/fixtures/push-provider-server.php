<?php

// A fake APNs / FCM / Google token endpoint for PushTokensNeverLoggedTest, served by `php -S` - every push is answered
// "this token is dead", so the clients take their most talkative path (logging + device removal)

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = (string) parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
header('Content-Type: application/json');

if (str_starts_with($path, '/3/device/')) {
    http_response_code(410);
    echo json_encode(['reason' => 'Unregistered']);

    return;
}

if ($path === '/token') {
    echo json_encode(['access_token' => 'local-access-token', 'expires_in' => 3599]);

    return;
}

if (str_ends_with($path, '/messages:send')) {
    http_response_code(400);
    echo json_encode(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token']]);

    return;
}

http_response_code(404);
echo '{}';
