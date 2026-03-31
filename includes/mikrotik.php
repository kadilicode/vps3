<?php
// ============================================
// KADILI NET - MikroTik Helper
// PHP 8.3 Compatible — Graceful error handling
// No white screens even when router is offline
// ============================================

declare(strict_types=1);

require_once __DIR__ . '/../vendor/routeros/Client.php';

use RouterOS\Client;
use RouterOS\Query;

class MikroTik
{
    // Default connection timeout (seconds)
    private const CONNECT_TIMEOUT = 8;
    private const SOCKET_TIMEOUT  = 15;

    // ------------------------------------------
    // Connection
    // ------------------------------------------

    /**
     * Attempt to connect to a MikroTik router.
     * Returns null on any failure — NEVER throws to callers.
     */
    public static function connect(array $router): ?Client
    {
        $host = trim((string) ($router['host'] ?? ''));
        $port = (int) ($router['port'] ?? 8728);
        $user = (string) ($router['username'] ?? 'admin');
        $pass = (string) ($router['password'] ?? '');

        if ($host === '') {
            error_log('MikroTik::connect — host is empty');
            return null;
        }

        try {
            return new Client([
                'host'           => $host,
                'user'           => $user,
                'pass'           => $pass,
                'port'           => $port,
                'timeout'        => self::CONNECT_TIMEOUT,
                'socket_timeout' => self::SOCKET_TIMEOUT,
            ]);
        } catch (\Throwable $e) {
            error_log("MikroTik::connect [{$host}:{$port}] — " . $e->getMessage());
            return null;
        }
    }

    // ------------------------------------------
    // Diagnostics
    // ------------------------------------------

    /**
     * Test whether a router is reachable and login succeeds.
     */
    public static function testConnection(array $router): bool
    {
        $client = self::connect($router);
        if ($client === null) {
            return false;
        }

        try {
            $res = $client->qr(new Query('/system/identity/print'));
            return is_array($res) && $res !== [];
        } catch (\Throwable $e) {
            error_log('MikroTik::testConnection — ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetch router identity name.
     */
    public static function getRouterIdentity(array $router): ?string
    {
        $client = self::connect($router);
        if ($client === null) {
            return null;
        }

        try {
            $res = $client->qr(new Query('/system/identity/print'));
            return isset($res[0]['name']) ? (string) $res[0]['name'] : null;
        } catch (\Throwable $e) {
            error_log('MikroTik::getRouterIdentity — ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Fetch router resource info (uptime, CPU, memory …).
     */
    public static function getResourceInfo(array $router): array
    {
        $client = self::connect($router);
        if ($client === null) {
            return [];
        }

        try {
            $res = $client->qr(new Query('/system/resource/print'));
            return (isset($res[0]) && is_array($res[0])) ? $res[0] : [];
        } catch (\Throwable $e) {
            error_log('MikroTik::getResourceInfo — ' . $e->getMessage());
            return [];
        }
    }

    // ------------------------------------------
    // Hotspot Users
    // ------------------------------------------

    /**
     * Add a hotspot user.
     *
     * @param array $userData  Keys: username, password, profile, comment (opt), limit-uptime (opt)
     */
    public static function addHotspotUser(array $router, array $userData): bool
    {
        $client = self::connect($router);
        if ($client === null) {
            return false;
        }

        try {
            $query = (new Query('/ip/hotspot/user/add'))
                ->equal('name',     (string) ($userData['username'] ?? ''))
                ->equal('password', (string) ($userData['password'] ?? ''))
                ->equal('profile',  (string) ($userData['profile']  ?? 'default'))
                ->equal('comment',  (string) ($userData['comment']  ?? 'KADILI NET'));

            if (!empty($userData['limit-uptime'])) {
                $query->equal('limit-uptime', (string) $userData['limit-uptime']);
            }

            $client->query($query)->read();
            return true;
        } catch (\Throwable $e) {
            error_log('MikroTik::addHotspotUser — ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Remove a hotspot user by username.
     */
    public static function removeHotspotUser(array $router, string $username): bool
    {
        $client = self::connect($router);
        if ($client === null) {
            return false;
        }

        try {
            $users = $client->query(
                '/ip/hotspot/user/print',
                [['name', '=', $username]]
            )->read();

            if (empty($users) || !isset($users[0]['.id'])) {
                return false;
            }

            $client->query(
                (new Query('/ip/hotspot/user/remove'))->equal('.id', (string) $users[0]['.id'])
            )->read();

            return true;
        } catch (\Throwable $e) {
            error_log('MikroTik::removeHotspotUser — ' . $e->getMessage());
            return false;
        }
    }

    /**
     * List currently active hotspot sessions.
     */
    public static function getActiveUsers(array $router): array
    {
        $client = self::connect($router);
        if ($client === null) {
            return [];
        }

        try {
            $res = $client->qr(new Query('/ip/hotspot/active/print'));
            return is_array($res) ? $res : [];
        } catch (\Throwable $e) {
            error_log('MikroTik::getActiveUsers — ' . $e->getMessage());
            return [];
        }
    }

    /**
     * List hotspot user profiles defined on the router.
     */
    public static function getProfiles(array $router): array
    {
        $client = self::connect($router);
        if ($client === null) {
            return [];
        }

        try {
            $res = $client->qr(new Query('/ip/hotspot/user/profile/print'));
            return is_array($res) ? $res : [];
        } catch (\Throwable $e) {
            error_log('MikroTik::getProfiles — ' . $e->getMessage());
            return [];
        }
    }

    // ------------------------------------------
    // Vouchers
    // ------------------------------------------

    /**
     * Add a voucher (hotspot user with uptime limit).
     *
     * @param int $durationSeconds  Total voucher validity in seconds
     */
    public static function addVoucher(
        array  $router,
        string $code,
        string $profile,
        int    $durationSeconds
    ): bool {
        $client = self::connect($router);
        if ($client === null) {
            return false;
        }

        try {
            // Convert seconds → "Xh" format (minimum 1 hour)
            $hours = max(1, (int) ceil($durationSeconds / 3600));

            $query = (new Query('/ip/hotspot/user/add'))
                ->equal('name',         $code)
                ->equal('password',     $code)
                ->equal('profile',      $profile)
                ->equal('limit-uptime', $hours . 'h')
                ->equal('comment',      'KADILI NET Voucher');

            $client->query($query)->read();
            return true;
        } catch (\Throwable $e) {
            error_log("MikroTik::addVoucher [{$code}] — " . $e->getMessage());
            return false;
        }
    }

    // ------------------------------------------
    // Session control
    // ------------------------------------------

    /**
     * Force-login a hotspot user by IP (used by captive portal).
     */
    public static function loginUser(
        array  $router,
        string $ip,
        string $username,
        string $password
    ): bool {
        $client = self::connect($router);
        if ($client === null) {
            return false;
        }

        try {
            $client->query(
                (new Query('/ip/hotspot/active/login'))
                    ->equal('ip',       $ip)
                    ->equal('user',     $username)
                    ->equal('password', $password)
            )->read();
            return true;
        } catch (\Throwable $e) {
            error_log('MikroTik::loginUser — ' . $e->getMessage());
            return false;
        }
    }
}
