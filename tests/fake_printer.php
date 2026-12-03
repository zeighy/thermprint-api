<?php
// Usage: php tests/fake_printer.php <port> <output-file>
// Accepts one TCP connection at a time and appends everything received to <output-file>.
$srv = stream_socket_server('tcp://127.0.0.1:' . (int)$argv[1], $e, $s);
while ($c = stream_socket_accept($srv, -1)) {
    file_put_contents($argv[2], stream_get_contents($c), FILE_APPEND);
    fclose($c);
    file_put_contents($argv[2] . '.done', '1', FILE_APPEND);
}
