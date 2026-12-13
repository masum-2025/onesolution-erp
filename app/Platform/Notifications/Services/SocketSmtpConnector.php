<?php

namespace App\Platform\Notifications\Services;

use App\Platform\Notifications\Contracts\SmtpConnector;
use App\Platform\Notifications\Models\CompanyMailServer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Connects to the checked IP itself (not the name again), so a name that
 * changes its answer between the check and the send cannot point inside our
 * network. TLS is always on and the certificate must match the host name.
 */
class SocketSmtpConnector implements SmtpConnector
{
    private const TIMEOUT_SECONDS = 15;

    public function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$v4, ...$v6]));
    }

    public function transport(CompanyMailServer $server, string $ip): TransportInterface
    {
        $transport = new EsmtpTransport(str_contains($ip, ':') ? "[{$ip}]" : $ip, $server->port, $server->encryption === 'ssl');
        if ($server->encryption === 'starttls') {
            $transport->setRequireTls(true);
        }
        $transport->setUsername($server->username);
        $transport->setPassword($server->password);

        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(self::TIMEOUT_SECONDS);
            $stream->setStreamOptions(['ssl' => ['peer_name' => $server->host, 'verify_peer' => true, 'verify_peer_name' => true]]);
        }

        return $transport;
    }
}
