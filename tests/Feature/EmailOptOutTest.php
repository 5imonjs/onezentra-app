<?php

namespace Tests\Feature;

use App\Mail\ProcessReminderNotification;
use App\Models\EmailOptOut;
use App\Models\EmailRecipient;
use App\Models\Permission;
use App\Models\RencanaKirim;
use App\Models\Role;
use App\Models\SjValidation;
use App\Models\User;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailOptOutTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(array $permSlugs, string $suffix = ''): User
    {
        $role = Role::firstOrCreate(['slug' => 'optout_test'.$suffix], ['name' => 'OptOut Test'.$suffix]);
        foreach ($permSlugs as $slug) {
            $perm = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'menu_group' => 'Test']);
            $role->permissions()->syncWithoutDetaching([$perm->id]);
        }
        $user = User::create([
            'email' => 'optout-'.uniqid().'@test.com', 'password' => 'password', 'full_name' => 'OptOut User'.$suffix,
            'kode_depo' => 'DPO', 'nama_depo' => 'Depo Test', 'level' => 'staff_logistic', 'status' => 'active',
        ]);
        $role->users()->attach($user->id);

        return $user;
    }

    private function blcUser(string $name, string $email, string $kodeDepo = 'DPT-A'): User
    {
        $role = Role::firstOrCreate(['slug' => 'blc'], ['name' => 'BLC']);
        $user = User::create([
            'email' => $email, 'password' => 'password', 'full_name' => $name,
            'kode_depo' => $kodeDepo, 'nama_depo' => 'Depo A', 'level' => 'blc', 'status' => 'active',
        ]);
        $role->users()->attach($user->id);

        return $user;
    }

    private function roleRecipient(string $documentType = 'sj_ba', string $trigger = 'reminder', string $field = 'TO'): EmailRecipient
    {
        return EmailRecipient::create([
            'document_type' => $documentType,
            'trigger' => $trigger,
            'kode_depo' => null,
            'field' => $field,
            'recipient_type' => 'role',
            'role_slug' => 'blc',
            'label' => 'BLC',
            'is_active' => true,
        ]);
    }

    public function test_index_requires_view_permission(): void
    {
        Sanctum::actingAs($this->userWith([]));

        $this->getJson('/api/v1/email-recipients/opt-outs')->assertForbidden();
    }

    public function test_store_requires_edit_permission(): void
    {
        $viewer = $this->userWith(['emails.view']);
        Sanctum::actingAs($viewer);
        $target = $this->blcUser('BLC Target', 'target@optout.test');

        $this->postJson('/api/v1/email-recipients/opt-outs', [
            'user_id' => $target->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ])->assertForbidden();

        $this->assertDatabaseCount('email_opt_outs', 0);
    }

    public function test_admin_can_create_list_and_delete_opt_out(): void
    {
        Sanctum::actingAs($this->userWith(['emails.view', 'emails.edit']));
        $target = $this->blcUser('BLC Target', 'target@optout.test');

        $created = $this->postJson('/api/v1/email-recipients/opt-outs', [
            'user_id' => $target->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ])->assertCreated()->json('data');

        $this->assertSame($target->id, $created['user_id']);
        $this->assertSame('sj_ba', $created['document_type']);
        $this->assertSame('reminder', $created['trigger']);
        $this->assertSame('target@optout.test', $created['user']['email']);

        $rows = $this->getJson('/api/v1/email-recipients/opt-outs?document_type=sj_ba&trigger=reminder')
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $rows);

        $this->deleteJson('/api/v1/email-recipients/opt-outs/'.$created['id'])->assertOk();
        $this->assertDatabaseCount('email_opt_outs', 0);
    }

    public function test_empty_document_and_trigger_are_stored_as_wildcards(): void
    {
        Sanctum::actingAs($this->userWith(['emails.view', 'emails.edit']));
        $target = $this->blcUser('BLC Target', 'target@optout.test');

        $this->postJson('/api/v1/email-recipients/opt-outs', ['user_id' => $target->id])
            ->assertCreated()
            ->assertJsonPath('data.document_type', EmailOptOut::ALL)
            ->assertJsonPath('data.trigger', EmailOptOut::ALL);
    }

    public function test_duplicate_opt_out_is_rejected(): void
    {
        Sanctum::actingAs($this->userWith(['emails.view', 'emails.edit']));
        $target = $this->blcUser('BLC Target', 'target@optout.test');

        EmailOptOut::create(['user_id' => $target->id, 'document_type' => 'sj_ba', 'trigger' => 'reminder']);

        $this->postJson('/api/v1/email-recipients/opt-outs', [
            'user_id' => $target->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ])->assertStatus(422)
            ->assertJsonPath('errors.user_id.0', 'Pengecualian yang sama sudah ada untuk user ini.');

        $this->assertDatabaseCount('email_opt_outs', 1);
    }

    public function test_trigger_must_belong_to_document(): void
    {
        Sanctum::actingAs($this->userWith(['emails.view', 'emails.edit']));
        $target = $this->blcUser('BLC Target', 'target@optout.test');

        $this->postJson('/api/v1/email-recipients/opt-outs', [
            'user_id' => $target->id,
            'document_type' => 'receiving',
            'trigger' => 'reminder',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('trigger');
    }

    public function test_inactive_user_is_rejected(): void
    {
        Sanctum::actingAs($this->userWith(['emails.view', 'emails.edit']));
        $target = $this->blcUser('BLC Target', 'target@optout.test');
        $target->update(['status' => 'inactive']);

        $this->postJson('/api/v1/email-recipients/opt-outs', [
            'user_id' => $target->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('user_id');
    }

    public function test_opted_out_user_is_removed_from_role_recipients(): void
    {
        $keep = $this->blcUser('BLC Keep', 'keep@optout.test');
        $excluded = $this->blcUser('BLC Excluded', 'excluded@optout.test');
        EmailRecipient::query()->delete();
        $this->roleRecipient();

        EmailOptOut::create([
            'user_id' => $excluded->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ]);

        $emails = app(EmailNotificationService::class)->resolveRecipients('sj_ba', 'reminder', 'TO', 'DPT-A');

        $this->assertContains($keep->email, $emails);
        $this->assertNotContains($excluded->email, $emails);
    }

    public function test_reminder_command_skips_opted_out_user(): void
    {
        Mail::fake();

        $keep = $this->blcUser('BLC Keep', 'keep@optout.test');
        $excluded = $this->blcUser('BLC Excluded', 'excluded@optout.test');
        EmailRecipient::query()->delete();
        $this->roleRecipient();
        EmailOptOut::create([
            'user_id' => $excluded->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ]);

        $rencana = RencanaKirim::create([
            'po_transporter' => 'PO-OPT-OUT',
            'kode_depo' => 'DPT-A',
            'nama_depo' => 'Depo A',
            'status' => 'SCHEDULED',
        ]);
        SjValidation::create([
            'rencana_kirim_id' => $rencana->id,
            'status' => 'IN_PROGRESS',
            'started_at' => now()->subMinutes(45),
        ]);

        $this->artisan('reminders:send-overdue')->assertSuccessful();

        Mail::assertSent(ProcessReminderNotification::class, function (ProcessReminderNotification $mail) use ($keep, $excluded): bool {
            return $mail->hasTo($keep->email) && ! $mail->hasTo($excluded->email);
        });
    }

    public function test_opt_out_only_applies_to_matching_trigger(): void
    {
        $keep = $this->blcUser('BLC Keep', 'keep@optout.test');
        $excluded = $this->blcUser('BLC Excluded', 'excluded@optout.test');
        EmailRecipient::query()->delete();
        $this->roleRecipient('sj_ba', 'reminder');
        $this->roleRecipient('sj_ba', 'validated');

        EmailOptOut::create([
            'user_id' => $excluded->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ]);

        $service = app(EmailNotificationService::class);

        $this->assertNotContains($excluded->email, $service->resolveRecipients('sj_ba', 'reminder', 'TO', 'DPT-A'));
        $this->assertContains($excluded->email, $service->resolveRecipients('sj_ba', 'validated', 'TO', 'DPT-A'));
        $this->assertContains($keep->email, $service->resolveRecipients('sj_ba', 'reminder', 'TO', 'DPT-A'));
    }

    public function test_wildcard_opt_out_excludes_user_from_every_trigger(): void
    {
        $excluded = $this->blcUser('BLC Excluded', 'excluded@optout.test');
        EmailRecipient::query()->delete();
        $this->roleRecipient('sj_ba', 'reminder');
        $this->roleRecipient('gate', 'checked_in');

        EmailOptOut::create([
            'user_id' => $excluded->id,
            'document_type' => EmailOptOut::ALL,
            'trigger' => EmailOptOut::ALL,
        ]);

        $service = app(EmailNotificationService::class);

        $this->assertNotContains($excluded->email, $service->resolveRecipients('sj_ba', 'reminder', 'TO', 'DPT-A'));
        $this->assertNotContains($excluded->email, $service->resolveRecipients('gate', 'checked_in', 'TO', 'DPT-A'));
    }

    public function test_opt_out_applies_to_explicit_user_recipient(): void
    {
        $excluded = $this->blcUser('BLC Excluded', 'excluded@optout.test');
        EmailRecipient::query()->delete();
        EmailRecipient::create([
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
            'kode_depo' => null,
            'field' => 'TO',
            'recipient_type' => 'user',
            'user_id' => $excluded->id,
            'label' => 'User langsung',
            'is_active' => true,
        ]);
        EmailOptOut::create([
            'user_id' => $excluded->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ]);

        $emails = app(EmailNotificationService::class)->resolveRecipients('sj_ba', 'reminder', 'TO', 'DPT-A');

        $this->assertNotContains($excluded->email, $emails);
    }

    public function test_direct_email_recipient_is_not_affected_by_opt_out(): void
    {
        $excluded = $this->blcUser('BLC Excluded', 'excluded@optout.test');
        EmailRecipient::query()->delete();
        EmailRecipient::create([
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
            'kode_depo' => null,
            'field' => 'TO',
            'recipient_type' => 'email',
            'email' => 'external@optout.test',
            'label' => 'Email langsung',
            'is_active' => true,
        ]);
        EmailOptOut::create([
            'user_id' => $excluded->id,
            'document_type' => 'sj_ba',
            'trigger' => 'reminder',
        ]);

        $emails = app(EmailNotificationService::class)->resolveRecipients('sj_ba', 'reminder', 'TO', 'DPT-A');

        $this->assertContains('external@optout.test', $emails);
    }
}
