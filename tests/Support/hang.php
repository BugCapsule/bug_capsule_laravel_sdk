<?php

declare(strict_types=1);

/*
 * A receiver that never answers: listens on 127.0.0.1:<port> (argv[1]) and
 * never accepts, so connections complete through the kernel backlog and the
 * request then hangs. Stopped by the test that started it.
 */

$server = stream_socket_server('tcp://127.0.0.1:' . (int) ($argv[1] ?? 0), $errno, $errstr);
if ($server === false) {
    exit(1);
}
sleep(300);
