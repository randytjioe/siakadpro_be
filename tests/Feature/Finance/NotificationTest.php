<?php

namespace Tests\Feature\Finance;

use App\Domain\Identity\Enums\Role;
use App\Domain\Identity\Models\Notification;
use App\Domain\Identity\Services\NotificationService;
use Tests\Support\BuildsFinanceWorld;
use Tests\TestCase;

/** Notifikasi dalam-aplikasi (rules/18): milik sendiri, tersimpan, dapat ditandai dibaca. */
class NotificationTest extends TestCase
{
    use BuildsFinanceWorld;

    public function test_pengguna_hanya_melihat_notifikasinya_sendiri_dengan_hitungan_belum_dibaca(): void
    {
        $a = $this->makeUser(Role::Mahasiswa);
        $b = $this->makeUser(Role::Mahasiswa);
        $service = app(NotificationService::class);
        $service->notify($a->id, 'invoice.created', 'Tagihan baru', 'UKT terbit');
        $service->notify($a->id, 'payment.paid', 'Pembayaran diterima', 'Lunas');
        $service->notify($b->id, 'invoice.created', 'Tagihan baru', 'Milik B');

        $this->signInAs(Role::Mahasiswa, $a);
        $res = $this->getJson('/api/v1/notifications')->assertOk();

        $this->assertSame(2, $res->json('meta.total'));
        $this->assertSame(2, $res->json('meta.unread'));
        $this->assertSame(['Pembayaran diterima', 'Tagihan baru'], array_column($res->json('data'), 'title'), 'terbaru dulu');
        $this->assertStringNotContainsString('Milik B', $res->getContent());
    }

    public function test_menandai_dibaca_mengubah_hitungan_dan_milik_orang_lain_404(): void
    {
        $a = $this->makeUser(Role::Mahasiswa);
        $b = $this->makeUser(Role::Mahasiswa);
        app(NotificationService::class)->notify($a->id, 'x', 'Judul', 'Isi');
        app(NotificationService::class)->notify($b->id, 'x', 'Punya B', 'Isi');
        $mine = Notification::query()->where('user_id', $a->id)->firstOrFail();
        $theirs = Notification::query()->where('user_id', $b->id)->firstOrFail();

        $this->signInAs(Role::Mahasiswa, $a);
        $this->postJson("/api/v1/notifications/{$theirs->id}/read")->assertNotFound();
        $this->assertNull($theirs->refresh()->read_at);

        $this->postJson("/api/v1/notifications/{$mine->id}/read")->assertOk()->assertJsonPath('data.read', true);
        $this->postJson("/api/v1/notifications/{$mine->id}/read")->assertOk();
        $this->getJson('/api/v1/notifications?unread=1')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('meta.unread', 0);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_semua_peran_dapat_membaca_notifikasinya(): void
    {
        foreach (Role::cases() as $role) {
            $user = $this->makeUser($role);
            app(NotificationService::class)->notify($user->id, 't', 'Halo', 'Isi');
            $this->signInAs($role, $user);
            $this->getJson('/api/v1/notifications')->assertOk()->assertJsonPath('meta.total', 1);
        }
    }

    public function test_notifikasi_massal_satu_query_per_potongan_dan_penerima_ganda_dikecilkan(): void
    {
        $users = collect(range(1, 3))->map(fn () => $this->makeUser(Role::Mahasiswa)->id)->all();

        app(NotificationService::class)->notifyMany([...$users, ...$users, 0], 'invoice.created', 'Tagihan', 'Isi', ['k' => 'v']);

        $this->assertSame(3, Notification::query()->count());
        $this->assertSame(['k' => 'v'], Notification::query()->first()->data);
        app(NotificationService::class)->notifyMany([], 'x', 'y', 'z');
        $this->assertSame(3, Notification::query()->count());
    }

    public function test_penerima_peran_kaprodi_dibatasi_ke_prodi_dan_pengguna_nonaktif_dilewati(): void
    {
        $campus = $this->makeCampus();
        $ti = $this->makeKaprodi($campus['ti']);
        $this->makeKaprodi($campus['si']);
        $inactive = $this->makeKaprodi($campus['ti']);
        $inactive->update(['is_active' => false]);

        $ids = app(NotificationService::class)->userIdsForRole(Role::Kaprodi, $campus['ti']->id);

        $this->assertSame([$ti->id], $ids);
        $this->assertCount(2, app(NotificationService::class)->userIdsForRole(Role::Kaprodi), 'tanpa prodi: semua kaprodi aktif');
    }

    public function test_notifikasi_dan_isinya_tidak_memuat_data_sensitif(): void
    {
        $w = $this->financeWorld();
        $student = $this->makeStudent($w['ti'], ['nik' => '9900123456789012']);
        $invoice = $this->makeInvoice($student, $w['period'], $w['ukt']);
        $va = $this->issueVa($student, $invoice);
        $this->flushHeaders();
        $this->postWebhook($this->webhookPayload($va, 3_800_000))->assertOk();

        $blob = Notification::query()->get()->map(fn ($n) => $n->title.$n->body.json_encode($n->data))->implode('|');
        $this->assertStringNotContainsString('9900123456789012', $blob);
        $this->assertStringNotContainsString($va, $blob);
    }
}
