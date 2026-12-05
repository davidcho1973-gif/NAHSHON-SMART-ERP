<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use LogicException;

/** Initial setup creates an account once; recovery and access changes use their own reviewed flows. */
final class InitialAdministrator
{
    public function seedLocal(): void
    {
        // Neither a deployment setting nor an accidental production db:seed may create an administrator.
        if (! app()->environment('local', 'testing') || ! config('smart_company.seed_admin')) {
            return;
        }

        $this->provision(
            (string) config('smart_company.admin_email'),
            (string) config('smart_company.admin_name'),
            (string) config('smart_company.admin_password'),
        );
    }

    /** @return array{status: string, user: ?User} */
    public function provision(
        string $email,
        string $name,
        #[\SensitiveParameter] ?string $password = null,
        bool $dryRun = false,
    ): array {
        $email = Str::lower(trim($email));
        $name = trim($name);
        Validator::make(compact('email', 'name', 'password'), [
            'email' => ['required', 'email:rfc', 'max:254'],
            'name' => ['required', 'string', 'max:255'],
            'password' => $password === null ? ['nullable'] : ['required', 'string', 'min:16',
                static function (string $attribute, mixed $value, \Closure $fail): void {
                    if (is_string($value) && strlen($value) > 72) {
                        $fail('The local administrator password must be at most 72 bytes.');
                    }
                }],
        ])->validate();

        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Initial administrator setup requires PostgreSQL.');
        }

        return $connection->transaction(function () use ($connection, $email, $name, $password, $dryRun): array {
            // The table can be empty: a row lock cannot serialize two concurrent first-admin requests.
            $connection->select('select pg_advisory_xact_lock(hashtext(?))', ['erp-initial-administrator']);

            $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            if ($existing) {
                return ['status' => 'existing_account', 'user' => $existing];
            }
            if (User::query()->where('access_role', 'super_admin')->exists()) {
                return ['status' => 'already_initialized', 'user' => null];
            }
            if ($dryRun) {
                return ['status' => 'would_create', 'user' => null];
            }

            $user = new User;
            $user->forceFill([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password ?? Str::password(64)),
                // Google verifies ownership on first login. No generated password is exposed or usable.
                'password_set_at' => $password === null ? null : now(),
                'access_role' => 'super_admin',
                'access_scope' => 'all_sites',
                'account_status' => 'active',
            ])->save();

            return ['status' => 'created', 'user' => $user];
        });
    }
}
