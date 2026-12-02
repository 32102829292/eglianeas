<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureAdminConfidentialityAcknowledged;
use App\Models\ClientDisconnection;
use App\Models\ClientSurveyResponse;
use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientDisconnectionAccessTest extends TestCase
{
    use RefreshDatabase;

    private function client(): User
    {
        $client = User::create([
            'name' => 'Disconnected Client',
            'email' => 'disconnected'.uniqid().'@gmail.com',
            'password' => bcrypt('secret'),
            'role' => User::ROLE_CLIENT,
            'email_verified_at' => now(),
            'approved_at' => now(),
            'confidentiality_acknowledged_at' => now(),
            'confidentiality_ack_version' => EnsureAdminConfidentialityAcknowledged::CURRENT_VERSION,
        ]);

        ClientSurveyResponse::create([
            'user_id' => $client->id,
            'overall_rating' => 5,
            'service_rating' => 5,
            'portal_rating' => 5,
            'comments' => null,
            'submitted_at' => now(),
        ]);

        return $client;
    }

    private function internal(string $role, string $label): User
    {
        return User::create([
            'name' => $label,
            'email' => strtolower($role).uniqid().'@example.com',
            'password' => bcrypt('secret'),
            'role' => $role,
            'email_verified_at' => now(),
            'confidentiality_acknowledged_at' => now(),
            'confidentiality_ack_version' => EnsureAdminConfidentialityAcknowledged::CURRENT_VERSION,
        ]);
    }

    private function disconnect(User $client, User $actor): ClientDisconnection
    {
        return ClientDisconnection::create([
            'client_id' => $client->id,
            'reason' => 'not_active',
            'details' => 'No longer availing services',
            'disconnected_at' => now()->toDateString(),
            'disconnected_by' => $actor->id,
        ]);
    }

    public function test_connected_client_can_access_portal(): void
    {
        $client = $this->client();

        $this->actingAs($client)
            ->get(route('client.dashboard'))
            ->assertOk();
    }

    public function test_connected_client_can_access_representative_shared_client_route(): void
    {
        $client = $this->client();

        $this->actingAs($client)
            ->get(route('profile.edit'))
            ->assertOk();
    }

    public function test_active_disconnection_denies_client_portal_route_groups(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'Disconnecting Staff');
        $this->disconnect($client, $staff);

        $this->actingAs($client)->get(route('client.pending-approval'))->assertForbidden();
        $this->actingAs($client)->get(route('client.survey.show'))->assertForbidden();
        $this->actingAs($client)->post(route('client.survey.store'), [])->assertForbidden();
        $this->actingAs($client)->get(route('client.dashboard'))->assertForbidden();
        $this->actingAs($client)->get(route('client.billing.index'))->assertForbidden();
        $this->actingAs($client)->get(route('client.collections.index'))->assertForbidden();
        $this->actingAs($client)->get(route('client.other-services.billing'))->assertForbidden();
        $this->actingAs($client)->get(route('client.service-tracker.index'))->assertForbidden();
        $this->actingAs($client)->post(route('client.service-tracker.concerns.store'), [])->assertForbidden();
        $this->actingAs($client)->get(route('client.documents.index'))->assertForbidden();
    }

    public function test_active_disconnection_denies_representative_shared_client_routes(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'Shared Route Staff');
        $this->disconnect($client, $staff);

        $document = Document::create([
            'user_id' => $staff->id,
            'client_id' => $client->id,
            'name' => 'Client document',
            'original_name' => 'document.pdf',
            'path' => 'documents/test.pdf',
            'mime_type' => 'application/pdf',
            'size' => 1024,
        ]);

        $this->actingAs($client)->get(route('security.index'))->assertForbidden();
        $this->actingAs($client)->post(route('security.pin'), [])->assertForbidden();
        $this->actingAs($client)->get(route('profile.edit'))->assertForbidden();
        $this->actingAs($client)->patch(route('profile.update'), [])->assertForbidden();
        $this->actingAs($client)->delete(route('profile.destroy'))->assertForbidden();
        $this->actingAs($client)->get(route('notifications.index'))->assertForbidden();
        $this->actingAs($client)->post(route('notifications.read-all'))->assertForbidden();
        $this->actingAs($client)->post(route('push.subscribe'), [])->assertForbidden();
        $this->actingAs($client)->get(route('push.vapid-key'))->assertForbidden();
        $this->actingAs($client)->get(route('payment.image', ['type' => 'gcash']))->assertForbidden();
        $this->actingAs($client)->get(route('documents.view', ['document' => $document]))->assertForbidden();
        $this->actingAs($client)->get(route('documents.file', ['document' => $document]))->assertForbidden();
    }

    public function test_reconnected_client_regains_portal_access(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'Reconnecting Staff');
        $disconnection = $this->disconnect($client, $staff);

        $this->actingAs($client)->get(route('client.dashboard'))->assertForbidden();

        $disconnection->update([
            'reconnected_at' => now()->toDateString(),
            'reconnected_by' => $staff->id,
        ]);

        $this->actingAs($client)->get(route('client.dashboard'))->assertOk();
    }

    public function test_closed_disconnection_history_does_not_block_access(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'History Staff');

        ClientDisconnection::create([
            'client_id' => $client->id,
            'reason' => 'not_active',
            'details' => 'Previously disconnected',
            'disconnected_at' => now()->subMonth()->toDateString(),
            'disconnected_by' => $staff->id,
            'reconnected_at' => now()->subWeek()->toDateString(),
            'reconnected_by' => $staff->id,
        ]);

        $this->actingAs($client)->get(route('client.dashboard'))->assertOk();
    }

    public function test_denied_access_does_not_mutate_client_or_disconnection_records(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'Audit Staff');
        $disconnection = $this->disconnect($client, $staff);

        $clientBefore = $client->fresh()->only(['id', 'name', 'email', 'role', 'approved_at']);
        $clientBefore['approved_at'] = $clientBefore['approved_at']?->toDateTimeString();
        $disconnectionBefore = $disconnection->fresh()->only([
            'id',
            'client_id',
            'reason',
            'details',
            'disconnected_at',
            'disconnected_by',
            'reconnected_at',
            'reconnected_by',
        ]);

        foreach (['disconnected_at', 'reconnected_at'] as $dateField) {
            $disconnectionBefore[$dateField] = $disconnectionBefore[$dateField]?->toDateString();
        }

        $this->actingAs($client)->get(route('client.dashboard'))->assertForbidden();
        $this->actingAs($client)->post(route('client.service-tracker.concerns.store'), [])->assertForbidden();

        $clientAfter = $client->fresh()->only(['id', 'name', 'email', 'role', 'approved_at']);
        $clientAfter['approved_at'] = $clientAfter['approved_at']?->toDateTimeString();

        $disconnectionAfter = $disconnection->fresh()->only([
            'id',
            'client_id',
            'reason',
            'details',
            'disconnected_at',
            'disconnected_by',
            'reconnected_at',
            'reconnected_by',
        ]);

        foreach (['disconnected_at', 'reconnected_at'] as $dateField) {
            $disconnectionAfter[$dateField] = $disconnectionAfter[$dateField]?->toDateString();
        }

        $this->assertSame($clientBefore, $clientAfter);
        $this->assertSame($disconnectionBefore, $disconnectionAfter);
        $this->assertSame(1, ClientDisconnection::where('client_id', $client->id)->count());
    }

    public function test_disconnected_client_can_still_log_out(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'Logout Staff');
        $this->disconnect($client, $staff);

        $this->actingAs($client)
            ->post(route('logout'))
            ->assertRedirect('/');

        $this->assertGuest();
    }

    public function test_administrative_staff_retain_authorized_access(): void
    {
        $client = $this->client();
        $staff = $this->internal(User::ROLE_STAFF, 'Portal Staff');
        $this->disconnect($client, $staff);

        foreach ([$staff, $this->internal(User::ROLE_ADMIN, 'Portal Admin')] as $internal) {
            $this->actingAs($internal)
                ->get(route('admin.clients.disconnected'))
                ->assertOk();
        }
    }

    public function test_admin_can_access_representative_shared_client_route(): void
    {
        $this->actingAs($this->internal(User::ROLE_ADMIN, 'Shared Route Admin'))
            ->get(route('profile.edit'))
            ->assertOk();
    }

    public function test_supervisor_can_access_representative_shared_client_route(): void
    {
        $this->actingAs($this->internal(User::ROLE_SUPERVISOR, 'Shared Route Supervisor'))
            ->get(route('profile.edit'))
            ->assertOk();
    }

    public function test_staff_can_access_representative_shared_client_route(): void
    {
        $this->actingAs($this->internal(User::ROLE_STAFF, 'Shared Route Staff User'))
            ->get(route('profile.edit'))
            ->assertOk();
    }
}
