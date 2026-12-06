<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/** Make an Overseer (game master) account from the command line, without the website's setup code. */
class CreateOverseer extends Command
{
    protected $signature = 'd100:overseer {--name=} {--email=}';

    protected $description = 'Create an Overseer (game master) account';

    public function handle(): int
    {
        $name = $this->option('name') ?: $this->ask('Name');
        $email = $this->option('email') ?: $this->ask('Email');
        $password = $this->secret('Password (12+ characters)');
        $v = Validator::make(compact('name', 'email', 'password'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', Password::defaults()],
        ]);
        if ($v->fails()) {
            foreach ($v->errors()->all() as $e) {
                $this->error($e);
            }

            return self::FAILURE;
        }
        User::create(['name' => $name, 'email' => strtolower($email), 'password' => $password, 'role' => User::ROLE_GM]);
        $this->info("Overseer {$name} created. Log in and turn on two-factor authentication.");

        return self::SUCCESS;
    }
}
