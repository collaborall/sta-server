<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Console\Commands;

use Collaborall\TestbedSensordataServer\Entities\User;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Throwable;

/**
 * Convenience installer: publishes config + migrations and runs migrate on
 * the SensorThings connection, then bootstraps an admin user.
 *
 * After migrations succeed, this command optionally seeds a single admin
 * user with a freshly-generated 24-char password (printed once to the
 * controlling TTY and never persisted to logs). The portal can then call
 * `POST /v1.1/auth/login` with those credentials and mint scoped Sanctum
 * tokens via `POST /v1.1/auth/tokens`.
 *
 * Refuses to overwrite an existing user pool — re-running the command on
 * an initialised instance prints a guidance message and exits without
 * touching data.
 */
final class InstallCommand extends Command
{
    /** @var string */
    protected $signature = 'sta:install
        {--connection= : Override the configured pgsql_sta connection name}
        {--force : Overwrite previously published config without prompting}
        {--skip-bootstrap : Skip admin-user bootstrap (migrations only)}
        {--email=admin@local : Email for the bootstrap admin user}
        {--name=Admin : Display name for the bootstrap admin user}
        {--print-token : Also mint and print a wildcard-ability token for docker-compose bootstrap}';

    /** @var string */
    protected $description = 'Publish the SensorThings config, run migrations, and bootstrap an admin user.';

    public function handle(): int
    {
        $option = $this->option('connection');
        $configured = config('sensorthings.connection', 'pgsql_sta');
        $connection = is_string($option) && $option !== ''
            ? $option
            : (is_string($configured) ? $configured : 'pgsql_sta');

        $this->components->info('Publishing SensorThings configuration.');
        $this->call('vendor:publish', [
            '--tag' => 'sensorthings-config',
            '--force' => (bool) $this->option('force'),
        ]);

        $this->components->info("Running SensorThings migrations on connection '{$connection}'.");
        $exit = (int) $this->call('migrate', [
            '--database' => $connection,
            '--force' => true,
        ]);

        if ($exit !== 0) {
            $this->components->error('Migration failed — see the error above.');

            return $exit;
        }

        if ((bool) $this->option('skip-bootstrap')) {
            $this->components->info('Skipping admin bootstrap (--skip-bootstrap).');

            return self::SUCCESS;
        }

        return $this->bootstrapAdmin($connection);
    }

    private function bootstrapAdmin(string $connection): int
    {
        $email = $this->stringOption('email', 'admin@local');
        $name = $this->stringOption('name', 'Admin');

        try {
            $existing = (int) DB::connection($connection)->table('users')->count();
        } catch (QueryException $e) {
            $this->components->error("Unable to read users table on '{$connection}': {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($existing > 0) {
            $this->components->warn('sta-server is already initialised — admin pool is non-empty.');
            $this->components->info('To reset credentials use a dedicated sta:user:reset command (out of scope here).');

            return self::SUCCESS;
        }

        $password = $this->generatePassword();

        try {
            DB::connection($connection)->table('users')->insert([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'created_at' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
                'updated_at' => new DateTimeImmutable('now', new DateTimeZone('UTC')),
            ]);
        } catch (Throwable $e) {
            $this->components->error("Failed to insert admin user: {$e->getMessage()}");

            return self::FAILURE;
        }

        $bootstrapToken = null;
        if ((bool) $this->option('print-token')) {
            $bootstrapToken = $this->mintBootstrapToken($email);
        }

        $this->printCredentials($email, $password, $bootstrapToken);

        return self::SUCCESS;
    }

    /**
     * Generate a 24-character password from a curated alphanumeric +
     * symbol pool, excluding visually ambiguous characters (0/O, 1/l/I)
     * so operators can copy the printed string accurately. Uses
     * `random_int()` for cryptographic-quality randomness.
     */
    private function generatePassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*-_=+?';
        $length = strlen($alphabet);
        $out = '';
        for ($i = 0; $i < 24; $i++) {
            $out .= $alphabet[random_int(0, $length - 1)];
        }

        return $out;
    }

    /**
     * Mint a wildcard-ability bootstrap token via the same code path the
     * AuthController uses, so the docker-compose bootstrap pipeline can
     * write the value straight into the portal's per-server token store
     * without an extra HTTP round-trip.
     *
     * reason: returning null on failure (instead of throwing) keeps the
     * install command from rolling back the freshly-created admin user —
     * the operator can mint a token manually after first login.
     */
    private function mintBootstrapToken(string $email): ?string
    {
        try {
            $user = User::query()->where('email', $email)->first();
            if (! $user instanceof User) {
                return null;
            }
            $tokenName = 'install-bootstrap-'.new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('YmdHis');

            /** @var object{plainTextToken: string} $token */
            $token = $user->createToken($tokenName, ['*']);

            return (string) $token->plainTextToken;
        } catch (Throwable $e) {
            $this->components->warn("Bootstrap token mint failed: {$e->getMessage()}");

            return null;
        }
    }

    private function printCredentials(string $email, string $password, ?string $bootstrapToken): void
    {
        $line = str_repeat('=', 60);
        $this->line($line);
        $this->line(' sta-server installed');
        $this->line($line);
        $this->line(" Admin email:    {$email}");
        $this->line(" Admin password: {$password}");
        if ($bootstrapToken !== null) {
            $this->line('');
            $this->line(" Bootstrap token: {$bootstrapToken}");
            $this->line(' (wildcard abilities — store securely, revoke after portal wiring)');
        }
        $this->line('');
        $this->line(' STORE THIS PASSWORD NOW — it will not be shown again.');
        $this->line(' First login: POST /v1.1/auth/login then create scoped tokens.');
        $this->line($line);
    }

    private function stringOption(string $key, string $default): string
    {
        $value = $this->option($key);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
