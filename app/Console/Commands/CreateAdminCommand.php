<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Creates a global admin account from interactive input.
 */
class CreateAdminCommand extends Command
{
    protected $signature = 'ithildin:create-admin {--force : Create another global admin when one already exists}';

    protected $description = 'Create a global admin';

    /**
     * Ask for the credentials and create the global admin.
     */
    public function handle(): int
    {
        if (! $this->option('force') && User::where('is_global_admin', true)->exists()) {
            $this->error('A global admin already exists; use --force to create another.');

            return self::FAILURE;
        }

        $username = $this->ask('Username');
        $password = $this->secret('Password (min 12 characters)');
        $this->secret('Confirm password');

        $user = new User(['username' => $username, 'password' => $password]);
        $user->is_global_admin = true;
        $user->save();

        $this->info("Global admin {$username} created.");

        return self::SUCCESS;
    }
}
