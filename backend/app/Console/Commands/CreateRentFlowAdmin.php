<?php

namespace App\Console\Commands;

use App\Models\AdminProfile;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateRentFlowAdmin extends Command
{
    protected $signature = 'rentflow:admin:create';
    protected $description = 'Create an administrator account through a restricted console prompt';

    public function handle(): int
    {
        if (User::query()->where('role', 'administrator')->exists()) {
            $this->error('The one-time administrator setup is already complete.');
            return self::FAILURE;
        }

        $name = $this->ask('Administrator full name');
        $username = $this->ask('Username (leave blank if using email)');
        $email = $this->ask('Email (leave blank if using username)');
        $username = $username ?: null;
        $email = $email ?: null;

        $validator = Validator::make(compact('name', 'username', 'email'), [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['nullable', 'required_without:email', 'string', 'max:255', 'unique:users,username'],
            'email' => ['nullable', 'required_without:username', 'email:rfc', 'regex:/^[^@\s]+@gmail\.com$/i', 'max:255', 'unique:users,email'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) $this->error($error);
            return self::FAILURE;
        }

        $password = $this->secret('Administrator password (minimum 10 characters)');
        $confirmation = $this->secret('Confirm password');
        if (strlen($password) < 10 || ! hash_equals($password, $confirmation)) {
            $this->error('The password must be at least 10 characters and both entries must match.');
            return self::FAILURE;
        }

        $user = DB::transaction(function () use ($name, $username, $email, $password) {
            if (User::query()->where('role', 'administrator')->lockForUpdate()->exists()) {
                return null;
            }
            $user = User::create(['name' => $name, 'username' => $username, 'email' => $email, 'password' => $password, 'role' => 'administrator', 'status' => 'active']);
            AdminProfile::create(['user_id' => $user->id, 'full_name' => $name]);
            return $user;
        });

        if (! $user) {
            $this->error('The one-time administrator setup has already been completed.');
            return self::FAILURE;
        }

        $this->info('Administrator account created with ID '.$user->id.'. The password was not displayed or stored in command arguments.');
        return self::SUCCESS;
    }
}
