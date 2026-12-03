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
$request['type'] = "get_recommendations";
$request['sessionId'] = $_COOKIE['session_token'];

$client = new rabbitMQClient("WebRabbitMQ.ini", "testServer");
$response = $client->send_request($request);

echo json_encode($response);
?>