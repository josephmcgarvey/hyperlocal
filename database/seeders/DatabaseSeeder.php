<?php

namespace Database\Seeders;

use App\Enums\AclAction;
use App\Enums\AclProtocol;
use App\Models\AclRule;
use App\Models\Device;
use App\Models\DeviceEndpoint;
use App\Models\DeviceKey;
use App\Models\EnrollmentToken;
use App\Models\Group;
use App\Models\Network;
use App\Models\Tag;
use App\Models\TmuxSession;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class DatabaseSeeder extends Seeder
{
    /**
     * Build a small but realistic hyperlocal for local development.
     *
     * The enrollment token minted here is printed once, exactly as the Filament
     * UI does — nothing recoverable is stored.
     */
    public function run(): void
    {
        $admin = User::factory()->admin()->create([
            'name' => 'Hyperlocal Admin',
            'email' => 'admin@hyperlocal.test',
        ]);

        User::factory()->operator()->create([
            'name' => 'Hyperlocal Operator',
            'email' => 'operator@hyperlocal.test',
        ]);

        User::factory()->viewer()->create([
            'name' => 'Hyperlocal Viewer',
            'email' => 'viewer@hyperlocal.test',
        ]);

        $network = Network::factory()->create([
            'name' => 'Development',
            'slug' => 'development',
            'ipv4_cidr' => '100.100.0.0/24',
            'ipv6_cidr' => 'fd7a:115c:a1e0::/48',
            'dns_settings' => ['search_domains' => ['dev.hyperlocal.internal']],
        ]);

        $serversTag = Tag::factory()->create([
            'network_id' => $network->id,
            'name' => 'Servers',
            'slug' => 'servers',
        ]);

        $laptopsTag = Tag::factory()->create([
            'network_id' => $network->id,
            'name' => 'Laptops',
            'slug' => 'laptops',
        ]);

        Group::factory()->create([
            'network_id' => $network->id,
            'name' => 'Engineering',
            'slug' => 'engineering',
        ]);

        $workstation = Device::factory()->inNetwork($network)->ownedBy($admin)->create([
            'hostname' => 'workstation',
            'display_name' => 'Main Workstation',
            'os' => 'linux',
            'os_version' => '24.04',
            'arch' => 'amd64',
            'ssh_user' => 'dev',
        ]);

        $buildBox = Device::factory()->inNetwork($network)->ownedBy($admin)->create([
            'hostname' => 'build-box',
            'display_name' => 'Build Box',
            'os' => 'linux',
            'os_version' => '24.04',
            'arch' => 'arm64',
            'ssh_user' => 'dev',
        ]);

        $laptop = Device::factory()->inNetwork($network)->offline()->create([
            'hostname' => 'laptop',
            'display_name' => 'Travel Laptop',
            'os' => 'darwin',
            'os_version' => '14.5',
            'arch' => 'arm64',
            'ssh_user' => 'dev',
        ]);

        $workstation->tags()->attach($laptopsTag);
        $buildBox->tags()->attach($serversTag);
        $laptop->tags()->attach($laptopsTag);

        foreach ([$workstation, $buildBox, $laptop] as $device) {
            DeviceKey::factory()->create(['device_id' => $device->id]);
            DeviceEndpoint::factory()->create(['device_id' => $device->id]);
        }

        TmuxSession::factory()->create([
            'device_id' => $workstation->id,
            'name' => 'main',
            'windows' => 3,
            'attached' => true,
            'working_directory' => '/home/dev/hyperlocal-control',
        ]);

        TmuxSession::factory()->create([
            'device_id' => $buildBox->id,
            'name' => 'ci',
            'windows' => 1,
            'attached' => false,
            'working_directory' => '/srv/builds',
        ]);

        // Least privilege: laptops may reach servers over SSH, nothing else is
        // permitted, and unmatched traffic is denied by default.
        AclRule::factory()->create([
            'network_id' => $network->id,
            'position' => 10,
            'action' => AclAction::Allow,
            'sources' => ['tag:laptops'],
            'destinations' => ['tag:servers'],
            'protocol' => AclProtocol::Tcp,
            'ports' => [22],
            'comment' => 'Laptops may SSH to servers.',
        ]);

        $plaintext = EnrollmentToken::generatePlaintext();

        EnrollmentToken::factory()->withPlaintext($plaintext)->create([
            'network_id' => $network->id,
            'created_by_id' => $admin->id,
            'description' => 'Seeded development token',
            'expires_at' => Carbon::now()->addDay(),
        ]);

        $this->command?->newLine();
        $this->command?->info('Seeded network "development" (100.100.0.0/24).');
        $this->command?->info('Sign in as admin@hyperlocal.test / password');
        $this->command?->warn("One-use enrollment token (shown once): {$plaintext}");
    }
}
