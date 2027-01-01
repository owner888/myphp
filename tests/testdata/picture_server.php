<?php

// The server of async_image_store_test.php, run by php -S: answers each request as MYPHP_FILES/answer.json says (its
// status, its headers, the file of its body) and adds the conditions it came with to MYPHP_FILES/log, a line each.
$dir = (string) getenv('MYPHP_FILES');
['status' => $status, 'headers' => $headers, 'body' => $body] = json_decode((string) file_get_contents("$dir/answer.json"), true);
file_put_contents("$dir/log", ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '-') . ' ' . ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '-') . "\n", FILE_APPEND);
http_response_code($status);
foreach ($headers as $name => $value) {
    header("$name: $value");
}
if ($status !== 304) {
    readfile("$dir/$body");
}
