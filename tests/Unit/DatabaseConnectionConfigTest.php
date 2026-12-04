<?php

namespace Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

class DatabaseConnectionConfigTest extends TestCase
{
    public function test_uses_wasmer_database_variables_when_laravel_names_are_missing(): void
    {
        $configuration = $this->loadConfiguration([
            'DB_HOST' => 'database.internal',
            'DB_NAME' => 'wasmer_database',
        ]);

        $this->assertSame('mysql', $configuration['default']);
        $this->assertSame('wasmer_database', $configuration['connections']['mysql']['database']);
    }

    public function test_defaults_to_sqlite_when_no_database_host_is_configured(): void
    {
        $configuration = $this->loadConfiguration([]);

        $this->assertSame('sqlite', $configuration['default']);
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, mixed>
     */
    private function loadConfiguration(array $environment): array
    {
        $keys = ['DB_CONNECTION', 'DB_HOST', 'DB_DATABASE', 'DB_NAME'];
        $original = [];
        $previousContainer = Container::getInstance();

        foreach ($keys as $key) {
            $original[$key] = [
                'env_exists' => array_key_exists($key, $_ENV),
                'env' => $_ENV[$key] ?? null,
                'server_exists' => array_key_exists($key, $_SERVER),
                'server' => $_SERVER[$key] ?? null,
                'process' => getenv($key),
            ];
        }

        Container::setInstance(new Application(dirname(__DIR__, 2)));

        try {
            foreach ($keys as $key) {
                if (array_key_exists($key, $environment)) {
                    $_ENV[$key] = $environment[$key];
                    $_SERVER[$key] = $environment[$key];
                    putenv($key.'='.$environment[$key]);

                    continue;
                }

                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            }

            return require dirname(__DIR__, 2).'/config/database.php';
        } finally {
            foreach ($keys as $key) {
                $state = $original[$key];

                if ($state['env_exists']) {
                    $_ENV[$key] = $state['env'];
                } else {
                    unset($_ENV[$key]);
                }

                if ($state['server_exists']) {
                    $_SERVER[$key] = $state['server'];
                } else {
                    unset($_SERVER[$key]);
                }

                if ($state['process'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['process']);
                }
            }

            Container::setInstance($previousContainer);
        }
    }
}
