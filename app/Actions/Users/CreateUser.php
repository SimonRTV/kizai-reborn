<?php

namespace App\Actions\Users;

use App\Actions\Stations\JoinStation;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateUser
{
    public function __construct(
        private SendUserPasswordSetupLink $sendPasswordSetupLink,
        private RecordUserManagementEvent $recordEvent,
        private JoinStation $joinStation,
    ) {}

    /**
     * Create a user and assign their roles.
     *
     * On a single-station install (`stations.auto_join`) the account also becomes a plain member of that station,
     * so the colleague does not need a separate invitation.
     *
     * @param  array{name: string, email: string, email_verified_at: CarbonInterface|null}  $attributes
     * @param  list<string>  $roleNames
     */
    public function handle(array $attributes, array $roleNames, ?User $actor = null): User
    {
        return DB::transaction(function () use ($attributes, $roleNames, $actor): User {
            $user = User::query()->create([
                ...$attributes,
                'password' => Str::password(40),
            ]);
            $user->syncRoles($roleNames);
            $station = $this->joinStation->automaticStation();

            if ($station !== null) {
                $this->joinStation->handle($station, $user);
            }

            $this->recordEvent->handle(
                $actor,
                $user,
                'created',
                __('Created the account and assigned its initial access.'),
                ['roles' => $roleNames],
            );
            $this->sendPasswordSetupLink->handle($user, $actor, invitation: true);

            return $user;
        });
    }
}
