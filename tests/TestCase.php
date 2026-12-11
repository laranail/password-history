<?php

declare(strict_types=1);

namespace Simtabi\Laranail\PasswordHistory\Tests;

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Orchestra\Testbench\TestCase as Orchestra;
use Simtabi\Laranail\PasswordHistory\Tests\Fixtures\User;
use Simtabi\Laranail\PasswordHistory\Providers\PasswordHistoryServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('laranail.password-history.model', User::class);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });

        $this->artisan('migrate')->run();
    }

    /**
     * The driver the suite is running on: sqlite unless DB_CONNECTION says otherwise.
     *
     * CI's migration job sets it to mysql or pgsql against a service container.
     * `MigrationsTest` asserts the live PDO driver matches, so a leg whose env var
     * failed to reach PHP fails instead of quietly re-running the sqlite suite.
     */
    public static function targetDriver(): string
    {
        $driver = getenv('DB_CONNECTION');

        return is_string($driver) && $driver !== '' ? $driver : 'sqlite';
    }

    protected function getPackageProviders($app): array
    {
        return [PasswordHistoryServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', $this->connectionConfig());
        // bcrypt at minimum cost: these tests hash constantly and assert
        // logic, not work factors.
        $app['config']->set('hashing.bcrypt.rounds', 4);
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionConfig(): array
    {
        return match (self::targetDriver()) {
            'mysql' => [
                'driver'    => 'mysql',
                'host'      => getenv('DB_HOST') ?: '127.0.0.1',
                'port'      => getenv('DB_PORT') ?: '3306',
                'database'  => getenv('DB_DATABASE') ?: 'password_history',
                'username'  => getenv('DB_USERNAME') ?: 'root',
                'password'  => getenv('DB_PASSWORD') ?: '',
                'charset'   => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
            ],
            'pgsql' => [
                'driver'   => 'pgsql',
                'host'     => getenv('DB_HOST') ?: '127.0.0.1',
                'port'     => getenv('DB_PORT') ?: '5432',
                'database' => getenv('DB_DATABASE') ?: 'password_history',
                'username' => getenv('DB_USERNAME') ?: 'postgres',
                'password' => getenv('DB_PASSWORD') ?: '',
                'charset'  => 'utf8',
            ],
            default => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
            ],
        };
    }
}
