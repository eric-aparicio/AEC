<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Platform administrators manage organizations (plans, limits, suspension).
 * They are deliberately created from the command line only.
 */
class MakePlatformAdmin extends Command
{
    protected $signature = 'aec:platform-admin {email} {--name=Platform Admin} {--password=}';

    protected $description = 'Create (or promote) a platform administrator';

    public function handle(): int
    {
        $email = strtolower($this->argument('email'));
        $user  = User::withoutGlobalScopes()->where('email', $email)->first();

        if ($user) {
            $user->forceFill(['role' => User::ROLE_PLATFORM_ADMIN, 'is_active' => true])->save();
            $this->info("{$email} is now a platform administrator.");
            return self::SUCCESS;
        }

        $tenant = Tenant::firstOrCreate(
            ['slug' => 'platform'],
            ['name' => 'AEC Platform', 'plan' => 'enterprise', 'is_active' => true]
        );

        $password = $this->option('password') ?: Str::password(16);
        User::create([
            'tenant_id'         => $tenant->id,
            'name'              => $this->option('name'),
            'email'             => $email,
            'password'          => $password,
            'role'              => User::ROLE_PLATFORM_ADMIN,
            'is_active'         => true,
        ])->forceFill(['email_verified_at' => now()])->save();

        $this->info("Platform administrator {$email} created.");
        if (! $this->option('password')) {
            $this->warn("Generated password: {$password}");
        }

        return self::SUCCESS;
    }
}
