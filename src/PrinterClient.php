<?php
declare(strict_types=1);

namespace Thermprint\Api;

final class PrinterClient
{
    public function __construct(private readonly Config $config)
    {
    }

    /** Sends a complete job to the printer, serialized with a lock so jobs never interleave. */
    public function send(string $data): void
    {
        $cfg = $this->config->get('printer');
        $lock = fopen($this->config->storage() . '/printer.lock', 'c');
        if ($lock === false) {
            throw new ApiException(500, 'server_error', 'Server storage is unavailable.');
        }
        try {
            $deadline = microtime(true) + (float)$cfg['lock_wait'];
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) > $deadline) {
                    throw new ApiException(503, 'printer_busy', 'Printer is busy, try again shortly.', ['Retry-After' => '5']);
                }
                usleep(100_000);
            }

            $sock = @stream_socket_client(
                'tcp://' . $cfg['host'] . ':' . (int)$cfg['port'], $errno, $errstr, (float)$cfg['connect_timeout']
            );
            if ($sock === false) {
                throw new ApiException(502, 'printer_unreachable', 'Could not connect to the printer.');
            }
            stream_set_timeout($sock, (int)$cfg['write_timeout']);
            $len = strlen($data);
            for ($off = 0; $off < $len;) {
                $n = @fwrite($sock, substr($data, $off, 32768));
                if ($n === false || $n === 0) {
                    fclose($sock);
                    throw new ApiException(502, 'printer_write_failed', 'Lost connection to the printer while printing.');
                }
                $off += $n;
            }
            @stream_socket_shutdown($sock, STREAM_SHUT_WR);
            fclose($sock);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
