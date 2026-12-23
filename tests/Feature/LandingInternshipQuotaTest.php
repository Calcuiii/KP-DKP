<?php

namespace Tests\Feature;

use App\Models\InternshipLocation;
use App\Models\Participant;
use App\Models\ParticipantApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingInternshipQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitors_can_check_all_locations_before_registration_without_a_navbar_item(): void
    {
        InternshipLocation::query()->delete();
        foreach ([
            ['Unit A', 'unknown', null],
            ['Unit B', 'full', 0],
            ['Unit C', 'limited', 3],
            ['Unit D', 'unavailable', null],
            ['Unit E', 'available', null],
        ] as $order => [$name, $status, $quota]) {
            InternshipLocation::create([
                'name' => $name,
                'display_order' => $order,
                'quota_status' => $status,
                'quota_available' => $quota,
            ]);
        }

        $response = $this->get(route('landing'))->assertOk()
            ->assertSeeInOrder([
                '</nav>', 'id="beranda"', 'href="'.route('chatbot').'"', 'href="#kuota-magang"',
                'id="layanan"', 'id="kuota-magang"', 'id="infografis"', 'id="faq"',
            ], false)
            ->assertSee('2 dari 5 lokasi')
            ->assertSeeInOrder(['Unit C', 'Kuota terbatas', '3 orang', 'Unit E', 'Kuota tersedia',
                'Unit A', 'Belum diperbarui', 'Unit B', 'Kuota penuh', '0 orang', 'Unit D', 'Tidak menerima']);

        self::assertStringNotContainsString('kuota-magang', strstr($response->getContent(), '</nav>', true));
        self::assertSame(1, substr_count($response->getContent(), '0 orang'));
        $this->assertGuest('peserta');
    }

    public function test_admin_changes_are_reflected_on_the_next_public_visit(): void
    {
        $location = InternshipLocation::firstOrFail();

        $this->actingAs(User::factory()->create(), 'web')
            ->patch(route('admin.internship-locations.update', $location), [
                'quota_status' => 'available',
                'quota_available' => 17,
            ])->assertSessionHasNoErrors()->assertRedirect();

        $this->app['auth']->guard('web')->logout();
        $this->get(route('landing'))->assertOk()
            ->assertSeeInOrder([$location->name, 'Diperbarui', 'Kuota tersedia', '17 orang'])
            ->assertSee('datetime="'.$location->fresh()->quota_updated_at->toDateString().'"', false);
    }

    public function test_empty_directory_shows_a_message_without_unusable_filters(): void
    {
        InternshipLocation::query()->delete();
        $this->get(route('landing'))->assertOk()
            ->assertSee('Dinas belum menerbitkan daftar lokasi magang.')
            ->assertDontSee('data-quota-search', false);
    }

    public function test_dashboard_goes_directly_from_guestbook_to_letter_upload_without_a_quota_card(): void
    {
        $participant = Participant::factory()->create(['email_verified_at' => now()]);
        $participant->applications()->create([
            'service_type' => ParticipantApplication::SERVICE_MAGANG_PKL,
            'status' => 'preparation',
        ]);

        $this->actingAs($participant, 'peserta')->get(route('peserta.dashboard'))
            ->assertOk()
            ->assertDontSee('id="lokasi-kuota"', false)
            ->assertDontSee('Tentukan lokasi magang')
            ->assertDontSee('#kuota-magang', false)
            ->assertDontSee('Upload bukti Buku Tamu untuk membuka')
            ->assertDontSee(InternshipLocation::firstOrFail()->name)
            ->assertSeeTextInOrder(['Isi dan buktikan Buku Tamu', 'Tahap 2', 'Siapkan dan upload surat permohonan']);
    }
}
