<?php

namespace Tests\Feature\Security;

use App\Models\AccountBlockedDevice;
use App\Models\AccountDevice;
use App\Models\AccountLoginEvent;
use App\Models\AccountLoginSession;
use App\Models\AccountSecurityAlert;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithLoginSecurity;
use Tests\TestCase;

/** Server-side sorting and pagination of the administrative security tables. */
class SecurityListingTest extends TestCase
{
    use InteractsWithLoginSecurity;
    use RefreshDatabase;

    private const RISKS = ['medium', 'critical', 'low', 'high'];

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);
        Mail::fake();
        config(['login-security.geolocation.provider' => 'none']);
        $this->customer = $this->makeCustomer();
    }

    /**
     * Each case lists the seeded row numbers in the expected ascending order.
     *
     * @return array<string, array{string, string, string, list<int>}>
     */
    public static function sortCases(): array
    {
        return [
            'login time' => ['login-activity', 'events', 'occurred_at', [0, 1, 2, 3]],
            'login result' => ['login-activity', 'events', 'result', [1, 3, 0, 2]],
            'login risk by severity' => ['login-activity', 'events', 'risk_level', [2, 0, 3, 1]],
            'session sign-in' => ['sessions', 'sessions', 'authenticated_at', [0, 1, 2, 3]],
            'session activity' => ['sessions', 'sessions', 'last_activity_at', [3, 2, 1, 0]],
            'session risk by severity' => ['sessions', 'sessions', 'risk_level', [2, 0, 3, 1]],
            'device last seen' => ['devices', 'devices', 'last_seen_at', [0, 1, 2, 3]],
            'device first seen' => ['devices', 'devices', 'first_seen_at', [3, 2, 1, 0]],
            'device system' => ['devices', 'devices', 'os', [1, 3, 2, 0]],
            'block time' => ['blocked-devices', 'blocks', 'blocked_at', [0, 1, 2, 3]],
            'block status' => ['blocked-devices', 'blocks', 'status', [1, 3, 0, 2]],
            'alert time' => ['alerts', 'alerts', 'created_at', [0, 1, 2, 3]],
            'alert title' => ['alerts', 'alerts', 'title', [3, 2, 1, 0]],
            'alert status' => ['alerts', 'alerts', 'status', [1, 0, 3, 2]],
            'alert risk by severity' => ['alerts', 'alerts', 'risk_level', [2, 0, 3, 1]],
        ];
    }

    /** @param list<int> $ascending */
    #[DataProvider('sortCases')]
    public function test_a_listing_sorts_in_both_directions(string $endpoint, string $key, string $sort, array $ascending): void
    {
        $ids = $this->seedRows($endpoint);
        $expected = array_map(fn (int $index) => $ids[$index], $ascending);
        $this->withToken($this->adminToken());

        $this->assertSame($expected, $this->listing($endpoint, $key, ['sort' => $sort, 'direction' => 'asc']));
        $this->assertSame(array_reverse($expected), $this->listing($endpoint, $key, ['sort' => $sort, 'direction' => 'desc']));
    }

    /** @return array<string, array{string, string}> */
    public static function endpoints(): array
    {
        return [
            'login activity' => ['login-activity', 'events'],
            'sessions' => ['sessions', 'sessions'],
            'devices' => ['devices', 'devices'],
            'blocked devices' => ['blocked-devices', 'blocks'],
            'alerts' => ['alerts', 'alerts'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_an_unknown_sort_key_keeps_the_default_newest_first_order(string $endpoint, string $key): void
    {
        $newestFirst = array_reverse($this->seedRows($endpoint));
        $this->withToken($this->adminToken());

        $this->assertSame($newestFirst, $this->listing($endpoint, $key, []));
        $this->assertSame($newestFirst, $this->listing($endpoint, $key, ['sort' => 'id;drop table', 'direction' => 'asc']));
        $this->assertSame($newestFirst, $this->listing($endpoint, $key, ['sort' => ['id'], 'direction' => 'sideways']));
    }

    #[DataProvider('endpoints')]
    public function test_the_page_size_is_honoured_with_an_accurate_last_page(string $endpoint, string $key): void
    {
        $newestFirst = array_reverse($this->seedRows($endpoint));
        $this->withToken($this->adminToken());

        $response = $this->getJson($this->url($endpoint, ['per_page' => 3, 'page' => 2]))
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonPath('meta.total', 4);

        $this->assertSame([$newestFirst[3]], array_column($response->json('data.'.$key), 'id'));

        $this->getJson($this->url($endpoint, ['per_page' => 5000]))->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    public function test_the_session_total_excludes_dead_tokens_and_expired_sessions(): void
    {
        $ids = $this->seedRows('sessions');

        // The newest two rows are dead, so filtering after pagination would
        // have returned an empty first page and a total of four.
        AccountLoginSession::query()->whereKey($ids[3])->update(['personal_access_token_id' => null]);
        AccountLoginSession::query()->whereKey($ids[2])->update(['expires_at' => now()->subMinute()]);
        AccountLoginSession::query()->whereKey($ids[1])->update(['expires_at' => now()->addDay()]);

        $response = $this->withToken($this->adminToken())
            ->getJson($this->url('sessions', ['per_page' => 2]))
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 1);

        $this->assertSame([$ids[1], $ids[0]], array_column($response->json('data.sessions'), 'id'));
    }

    public function test_sorting_does_not_bypass_the_permission(): void
    {
        $token = $this->token($this->signInStaff($this->staff('waiter-waitress'))->assertOk());

        foreach (self::endpoints() as [$endpoint]) {
            $this->withToken($token)
                ->getJson($this->url($endpoint, ['sort' => 'risk_level', 'direction' => 'asc']))
                ->assertForbidden();
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<int>
     */
    private function listing(string $endpoint, string $key, array $query): array
    {
        return array_column($this->getJson($this->url($endpoint, $query))->assertOk()->json('data.'.$key), 'id');
    }

    /** @param array<string, mixed> $query */
    private function url(string $endpoint, array $query): string
    {
        // The administrator's own sign-in is recorded too; only customers are listed.
        return '/api/v1/admin/security/'.$endpoint.'?'.http_build_query(
            ['account_type' => 'customer', 'active_only' => 0] + $query
        );
    }

    /**
     * Four rows, oldest first.
     *
     * @return list<int>
     */
    private function seedRows(string $endpoint): array
    {
        return array_map(function (int $index) use ($endpoint): int {
            $at = now()->startOfSecond()->subDays(10 - $index);

            return match ($endpoint) {
                'login-activity' => $this->store(new AccountLoginEvent, [
                    'result' => $index % 2 === 0 ? 'success' : 'failure',
                    'risk_level' => self::RISKS[$index],
                    'occurred_at' => $at,
                ]),
                'sessions' => $this->store(new AccountLoginSession, [
                    'public_id' => (string) Str::uuid(),
                    'personal_access_token_id' => $this->customer->createToken('row-'.$index)->accessToken->getKey(),
                    'risk_level' => self::RISKS[$index],
                    'authenticated_at' => $at,
                    'last_activity_at' => now()->subMinutes($index),
                ]),
                'devices' => $this->device($index, $at),
                'blocked-devices' => $this->store(new AccountBlockedDevice, [
                    'account_device_id' => $this->device($index, $at),
                    'blocked_at' => $at,
                    'unblocked_at' => $index % 2 === 0 ? $at->copy()->addHour() : null,
                ]),
                'alerts' => $this->store(new AccountSecurityAlert, [
                    'type' => AccountSecurityAlert::TYPE_NEW_DEVICE,
                    'title' => ['Delta', 'Charlie', 'Bravo', 'Alpha'][$index],
                    'status' => ['open', 'acknowledged', 'reviewed', 'open'][$index],
                    'risk_level' => self::RISKS[$index],
                    'created_at' => $at,
                ]),
            };
        }, [0, 1, 2, 3]);
    }

    private function device(int $index, Carbon $at): int
    {
        return $this->store(new AccountDevice, [
            'device_key' => hash('sha256', 'device-'.$index),
            'os_family' => ['windows', 'android', 'macos', 'ios'][$index],
            'first_seen_at' => now()->subYear()->subDays($index),
            'last_seen_at' => $at,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function store(AccountLoginEvent|AccountLoginSession|AccountDevice|AccountBlockedDevice|AccountSecurityAlert $model, array $attributes): int
    {
        $model->forceFill([
            'authenticatable_type' => $this->customer->getMorphClass(),
            'authenticatable_id' => $this->customer->getKey(),
        ] + $attributes)->save();

        return $model->id;
    }

    private function adminToken(): string
    {
        return $this->token($this->signInStaff($this->staff('super-admin'))->assertOk());
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'-'.bin2hex(random_bytes(3)).'@example.test',
            'password' => bcrypt('correct-horse-2026'),
            'is_active' => true,
        ]);
        $user->roles()->attach(Role::query()->where('slug', $role)->sole());

        return $user;
    }
}
