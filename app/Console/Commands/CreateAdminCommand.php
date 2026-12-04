<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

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

        $username = trim((string) $this->ask('Username'));
        $password = $this->secret('Password (min 12 characters)');
        $confirmation = $this->secret('Confirm password');

        $validator = Validator::make(
            ['username' => $username, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'username' => ['required', 'string', 'max:255', 'unique:users,username'],
                'password' => ['required', 'string', 'min:12', 'confirmed'],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = new User(['username' => $username, 'password' => $password]);
        $user->is_global_admin = true;
        $user->save();

        $this->info("Global admin {$username} created.");

        return self::SUCCESS;
    }
}
