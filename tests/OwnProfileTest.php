<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Eloquent\Model;

/**
 * system/admin/profile and system/admin/password for the administrator who is signed in, with and without a role.
 */
class OwnProfileTest extends \DreamFactory\Core\Testing\TestCase
{
    const PREFIX = 'own_profile_';

    protected $serviceId = 'system';

    public function setUp(): void
    {
        parent::setUp();
        // as in a request: only the fields of the model are saved
        Model::reguard();
        $this->cleanup();
    }

    public function tearDown(): void
    {
        Session::flush();
        $this->cleanup();
        parent::tearDown();
    }

    protected function cleanup()
    {
        User::where('email', 'like', static::PREFIX . '%')->delete();
    }

    protected function makeUser($name, $admin)
    {
        return Model::unguarded(function () use ($name, $admin) {
            return User::create([
                'name'         => $name,
                'first_name'   => 'First',
                'last_name'    => $name,
                'email'        => static::PREFIX . $name . '@example.com',
                'password'     => 'Old-Pass-4711-word',
                'is_active'    => true,
                'is_sys_admin' => $admin,
            ]);
        });
    }

    /** Signs in, with a role that has these accesses of the system service when they are given. */
    protected function signIn($user, ?array $components = null)
    {
        Session::setUserInfoWithJWT($user);
        Session::put('has_role', $components !== null);
        if ($components !== null) {
            Session::put('role.services', array_map(static fn($component, $mask) => [
                'service' => 'system', 'component' => $component, 'verb_mask' => $mask, 'requestor_mask' => 3,
            ], array_keys($components), $components));
        }
        $this->service = ServiceManager::getService('system');
    }

    public function testAdministratorWithRoleReadsAndChangesTheOwnProfile()
    {
        $other = $this->makeUser('other', true);
        $user = $this->makeUser('restricted', true);
        $this->signIn($user, ['admin/profile' => 31]);
        $this->assertFalse(Session::isSysAdmin());

        $rs = $this->makeRequest(Verbs::GET, 'admin/profile');
        $this->assertEquals(200, $rs->getStatusCode());
        $this->assertSame($user->email, $rs->getContent()['email']);

        foreach ([Verbs::POST, Verbs::PUT, Verbs::PATCH] as $i => $verb) {
            $rs = $this->makeRequest($verb, 'admin/profile', [], [
                'phone' => '555-010' . $i, 'id' => $other->id, 'is_root_admin' => true, 'is_active' => false,
            ]);
            $this->assertEquals(200, $rs->getStatusCode());
            $this->assertSame('555-010' . $i, User::find($user->id)->phone);
        }

        // only the fields of a profile, and only of the own account
        $row = DB::table('user')->where('id', $user->id)->first();
        $this->assertEquals([1, 1], [(int)$row->is_active, (int)$row->is_sys_admin]);
        $this->assertEmpty(User::find($other->id)->phone);
    }

    public function testNewEmailNeedsTheCurrentPassword()
    {
        $user = $this->makeUser('mail', true);
        $this->signIn($user, ['admin/profile' => 31]);
        $new = static::PREFIX . 'mail2@example.com';

        $this->assertEquals(400, $this->makeRequest(Verbs::PUT, 'admin/profile', [], ['email' => $new])->getStatusCode());
        $rs = $this->makeRequest(Verbs::PUT, 'admin/profile', [], ['email' => $new, 'current_password' => 'Old-Pass-4711-word']);
        $this->assertEquals(200, $rs->getStatusCode());
        $this->assertNotEmpty($rs->getContent()['session_token']);
        $this->assertSame($new, User::find($user->id)->email);
    }

    public function testAdministratorWithoutRoleAsBefore()
    {
        $user = $this->makeUser('full', true);
        $this->signIn($user);

        $rs = $this->makeRequest(Verbs::GET, 'admin/profile');
        $this->assertEquals(200, $rs->getStatusCode());
        $this->assertSame($user->email, $rs->getContent()['email']);
    }

    public function testOtherAccountsHaveNoAdministratorProfile()
    {
        $this->signIn($this->makeUser('person', false), ['admin/profile' => 31]);
        foreach ([Verbs::GET, Verbs::POST] as $verb) {
            $this->assertEquals(401, $this->makeRequest($verb, 'admin/profile', [], ['phone' => '1'])->getStatusCode());
        }

        Session::flush();
        $this->service = ServiceManager::getService('system');
        $this->assertEquals(401, $this->makeRequest(Verbs::GET, 'admin/profile')->getStatusCode());
    }
}
