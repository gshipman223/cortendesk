<?php

// Modified by GIA Consulting: chunked package upload, sha256, and one-job download authorisation.

use App\Livewire\Mgmt\DeviceManage;
use App\Livewire\Mgmt\Packages;
use App\Models\MgmtFile;
use App\Models\MgmtJob;
use App\Models\MgmtPackage;
use App\Models\User;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Signer;
use Livewire\Livewire;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(function () {
    mgmtUseTestKey();
    $this->root = sys_get_temp_dir().'/mgmt-pkg-'.bin2hex(random_bytes(4));
    config(['mgmt.package_path' => $this->root.'/packages', 'mgmt.files_path' => $this->root.'/files']);
    $this->admin = User::factory()->admin()->create();
});
afterEach(function () {
    Signer::useSecretKeyForTesting(null);
    exec('rm -rf '.escapeshellarg($this->root));
});

function mgmtUploadPackage(User $user, string $bytes, string $name = 'Setup Tool.msi'): MgmtPackage
{
    $start = test()->actingAs($user)->postJson('/mgmt/uploads', ['purpose' => 'package', 'filename' => $name, 'size' => strlen($bytes)])->assertOk();
    $token = $start->json('token');
    $half = intdiv(strlen($bytes), 2);
    test()->call('POST', '/mgmt/uploads/'.$token.'?offset=0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], substr($bytes, 0, $half))
        ->assertOk()->assertJson(['received' => $half]);
    // A retried or out-of-order chunk is refused with the server's offset.
    test()->call('POST', '/mgmt/uploads/'.$token.'?offset=0', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], 'zzz')
        ->assertStatus(409)->assertJson(['received' => $half]);
    test()->call('POST', '/mgmt/uploads/'.$token.'?offset='.$half, [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], substr($bytes, $half))
        ->assertOk()->assertJson(['received' => strlen($bytes)]);

    Livewire::actingAs($user)->test(Packages::class)
        ->set('uploadToken', $token)->set('name', 'Setup Tool')->set('version', '1.0')
        ->set('kind', 'msi')->set('platform', 'windows')->set('arch', 'x86_64')->set('silentArgs', '/qn')
        ->call('savePackage')->assertHasNoErrors();

    return MgmtPackage::latest('id')->firstOrFail();
}

it('assembles chunks, records the sha256 and stores under a random name', function () {
    $bytes = random_bytes(70_000);
    $pkg = mgmtUploadPackage($this->admin, $bytes);

    expect($pkg->sha256)->toBe(hash('sha256', $bytes))
        ->and($pkg->size)->toBe(70_000)
        ->and($pkg->filename)->toBe('Setup Tool.msi')
        ->and(basename($pkg->storage_path))->toMatch('/^[0-9a-f-]{36}\.bin$/')
        ->and(str_starts_with($pkg->storage_path, $this->root.'/packages/'))->toBeTrue()
        ->and(file_get_contents($pkg->storage_path))->toBe($bytes);
});

it('refuses uploads from users without software admin and chunks to another user\'s upload', function () {
    $this->actingAs(User::factory()->create())->postJson('/mgmt/uploads', ['purpose' => 'package', 'filename' => 'x.msi', 'size' => 10])->assertForbidden();

    $token = $this->actingAs($this->admin)->postJson('/mgmt/uploads', ['purpose' => 'package', 'filename' => 'x.msi', 'size' => 10])->json('token');
    $other = User::factory()->admin()->create();
    $this->actingAs($other)->call('POST', '/mgmt/uploads/'.$token.'?offset=0', [], [], [], [], '0123456789')->assertNotFound();

    $this->actingAs($this->admin)->call('POST', '/mgmt/uploads/'.$token.'?offset=0', [], [], [], [], str_repeat('x', 11))->assertStatus(409);
});

it('serves a package only to the device whose job it is, within a small retry budget', function () {
    $bytes = random_bytes(5000);
    $pkg = mgmtUploadPackage($this->admin, $bytes);
    $d = mgmtDevice();
    $token = mgmtToken($d);
    $job = app(JobService::class)->create($d, 'software.install', DeviceManage::installParams($pkg), $this->admin);

    expect($job->params['url_path'])->toBe('/api/mgmt/download/'.$job->ulid)
        ->and($job->params['sha256'])->toBe($pkg->sha256);

    test()->get('/api/mgmt/download/'.$job->ulid)->assertStatus(401);

    $other = mgmtDevice();
    test()->withToken(mgmtToken($other))->get('/api/mgmt/download/'.$job->ulid)->assertNotFound();

    $res = test()->withToken($token)->get('/api/mgmt/download/'.$job->ulid)->assertOk();
    expect($res->headers->get('X-Content-SHA256'))->toBe(hash('sha256', $bytes))
        ->and($res->streamedContent())->toBe($bytes);

    foreach (range(2, 5) as $_) {
        test()->withToken($token)->get('/api/mgmt/download/'.$job->ulid)->assertOk();
    }
    test()->withToken($token)->get('/api/mgmt/download/'.$job->ulid)->assertStatus(429);

    $job2 = app(JobService::class)->create($d, 'software.install', DeviceManage::installParams($pkg), $this->admin);
    $job2->update(['state' => 'succeeded']);
    test()->withToken($token)->get('/api/mgmt/download/'.$job2->ulid)->assertStatus(410);

    $job3 = app(JobService::class)->create($d, 'software.install', DeviceManage::installParams($pkg), $this->admin);
    file_put_contents($pkg->storage_path, 'tampered');
    test()->withToken($token)->get('/api/mgmt/download/'.$job3->ulid)->assertNotFound()->assertJson(['error' => 'file_missing']);

    $ping = app(JobService::class)->create($d, 'agent.ping', [], $this->admin);
    test()->withToken($token)->get('/api/mgmt/download/'.$ping->ulid)->assertNotFound();
});

it('accepts a file.pull upload once, within max_bytes, with its sha256', function () {
    $d = mgmtDevice();
    $token = mgmtToken($d);
    $job = app(JobService::class)->create($d, 'file.pull', ['path' => 'C:\\Logs\\app.log', 'max_bytes' => 100], $this->admin);

    test()->call('POST', '/api/mgmt/upload/'.$job->ulid, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], str_repeat('a', 101))->assertStatus(413);
    expect(MgmtFile::count())->toBe(0);

    test()->call('POST', '/api/mgmt/upload/'.$job->ulid, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], 'hello')
        ->assertOk()->assertJson(['size' => 5, 'sha256' => hash('sha256', 'hello')]);
    expect(MgmtFile::sole())->filename->toBe('app.log')->direction->toBe('pull');

    test()->call('POST', '/api/mgmt/upload/'.$job->ulid, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token], 'again')->assertStatus(410);

    // Pulled files are downloadable by console users who can see the device.
    $this->actingAs($this->admin)->get('/mgmt/files/'.MgmtFile::sole()->id)->assertOk();
    $this->actingAs(User::factory()->create())->get('/mgmt/files/'.MgmtFile::sole()->id)->assertForbidden();
});
