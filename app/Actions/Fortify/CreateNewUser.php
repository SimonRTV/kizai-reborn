<?php

namespace App\Actions\Fortify;

use App\Actions\Stations\AssignStationTeamRole;
use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules, ProfileValidationRules;

    public function __construct(private AssignStationTeamRole $assignStationTeamRole) {}

    /**
     * Validate and create a newly registered user together with the station team role (one transaction).
     *
     * Public registration never joins a station automatically (`stations.auto_join` only applies to accounts
     * created by an administrator): the registrant still needs an invitation.
     *
     * @param  array<string, string>  $input
     */
    public function create(array $input): User
    {
        $input['email'] = User::normalizeEmail($input['email']);

        Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input): User {
            $user = User::create([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
            ]);

            $this->assignStationTeamRole->handle($user);

            return $user;
        });
    }
}
