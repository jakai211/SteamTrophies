<?php
require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');

header('Content-Type: application/json');

if (empty($_COOKIE['session_token']))
{
    $response = array();
    $response['success'] = false;
    $response['message'] = "not logged in";
    echo json_encode($response);
    exit();
}

$request = array();
$request['sessionId'] = $_COOKIE['session_token'];

if ($_SERVER['REQUEST_METHOD'] == 'GET')
{
    $request['type'] = "get_notifications";
}
else
{
    $request['type'] = "mark_notifications_read";
}

$client = new rabbitMQClient("WebRabbitMQ.ini", "testServer");
$response = $client->send_request($request);

echo json_encode($response);
?>