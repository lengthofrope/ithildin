<?php

use App\Invitations\InvitationUnavailable;
use App\Invitations\Invitations;
use App\Models\Invitation;
use App\Models\MembershipEvent;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MembershipAction;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Run the test body on a second connection to the test database that is not wrapped in the test transaction,
 * so another process sees its rows; the realm and users it names are deleted afterwards.
 */
function onCommittedConnection(Closure $body): void
{
    config(['database.connections.committed' => config('database.connections.pgsql')]);
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('committed');
    DB::statement("set lock_timeout = '10s'");

    try {
        $body();
    } finally {
        Realm::query()->where('name', 'Concurrent accept')->delete();
        User::query()->whereIn('username', ['inviter', 'first', 'second'])->delete();
        DB::setDefaultConnection($default);
        DB::purge('committed');
    }
}

/**
 * Fork a process that accepts the token as "first" on its own database connection and holds the invitation row locked
 * for a while after marking it accepted; returns the process id and the parent's end of the socket the child reports on.
 *
 * @return array{int, resource}
 */
function acceptInChildHoldingTheLock(string $token): array
{
    [$parentEnd, $childEnd] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $pid = pcntl_fork();

    if ($pid !== 0) {
        fclose($childEnd);

        return [$pid, $parentEnd];
    }

    fclose($parentEnd);
    try {
        $inheritedPdosKeptOpenUntilExit = [DB::connection('committed')->getPdo(), DB::connection('committed')->getRawReadPdo()];
        DB::purge('committed');
        MembershipEvent::creating(function () use ($childEnd): void {
            fwrite($childEnd, "locked\n");
            usleep(500_000);
        });
        app(Invitations::class)->accept($token, 'first', 'correct horse battery');
        fwrite($childEnd, "accepted\n");
    } catch (Throwable $exception) {
        fwrite($childEnd, 'failed: '.$exception->getMessage()."\n");
    } finally {
        posix_kill(posix_getpid(), SIGKILL);
    }
}

it('lets only one of two concurrent accepts of the same token succeed', function () {
    onCommittedConnection(function (): void {
        $realm = Realm::factory()->create(['name' => 'Concurrent accept']);
        $token = app(Invitations::class)->create(
            User::factory()->globalAdmin()->create(['username' => 'inviter']),
            $realm,
            RealmRole::Contributor,
            'Sam Jansen',
            null,
        );

        [$pid, $socket] = acceptInChildHoldingTheLock($token);
        expect(trim((string) fgets($socket)))->toBe('locked');

        $second = fn () => app(Invitations::class)->accept($token, 'second', 'correct horse battery');

        expect($second)->toThrow(InvitationUnavailable::class);
        $childResult = trim((string) fgets($socket));
        pcntl_waitpid($pid, $status);
        fclose($socket);

        $first = User::query()->where('username', 'first')->first();
        expect($childResult)->toBe('accepted')
            ->and(User::query()->where('username', 'second')->exists())->toBeFalse()
            ->and(RealmMembership::query()->where('realm_id', $realm->id)->pluck('user_id')->all())->toBe([$first?->id])
            ->and(Invitation::query()->where('realm_id', $realm->id)->sole()->accepted_by_id)->toBe($first?->id)
            ->and(MembershipEvent::query()->where('realm_id', $realm->id)->where('action', MembershipAction::Joined)->count())->toBe(1);
    });
});
