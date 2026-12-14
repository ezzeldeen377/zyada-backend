<?php

namespace App\Database\Connectors;

use Illuminate\Database\Connectors\MySqlConnector;
use PDOException;

class ResilientMySqlConnector extends MySqlConnector
{
    /**
     * Retry transient MySQL code 2002 ("Operation not permitted") connection bursts
     * with jittered backoff so concurrent spikes survive shared-host rate limits.
     */
    public function createConnection($dsn, array $config, array $options)
    {
        $backoffRangesUs = [
            [180000, 320000],
            [350000, 550000],
            [550000, 800000],
        ];

        $attempt = 0;

        while (true) {
            try {
                return parent::createConnection($dsn, $config, $options);
            } catch (PDOException $e) {
                $isTransientRateLimit = ((int) $e->getCode() === 2002)
                    || str_contains($e->getMessage(), 'Operation not permitted')
                    || str_contains($e->getMessage(), '[2002]');

                if (!$isTransientRateLimit || $attempt >= count($backoffRangesUs)) {
                    throw $e;
                }

                [$minUs, $maxUs] = $backoffRangesUs[$attempt];
                $attempt++;
                usleep(random_int($minUs, $maxUs));
            }
        }
    }
}
