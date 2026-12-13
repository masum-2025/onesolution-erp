<?php

namespace App\Platform\Notifications\Contracts;

use App\Platform\Notifications\Models\CompanyMailServer;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Reaches a company's own mail server (MAIL-CO): looks the host up, and
 * opens a transport to one checked address of it.
 */
interface SmtpConnector
{
    /**
     * Every IP address the host name points to (empty when it is unknown).
     *
     * @return list<string>
     */
    public function addresses(string $host): array;

    /** A transport to $ip, checking the certificate against the server's host name. */
    public function transport(CompanyMailServer $server, string $ip): TransportInterface;
}
