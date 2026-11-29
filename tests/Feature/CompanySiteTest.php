<?php

namespace Tests\Feature;

use App\Models\CompanySite;
use App\Models\User;
use App\Support\CompanyTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Web Company: company-profile websites from templates, edited as blocks, public at /web/{slug}. */
class CompanySiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_from_template_edit_and_publish(): void
    {
        $user = User::factory()->create(['store_name' => 'PT Maju Jaya']);
        Sanctum::actingAs($user);
        $this->getJson('/api/company-site')->assertOk()->assertJson(['site' => null])->assertJsonCount(7, 'templates');
        $this->postJson('/api/company-site', ['template' => 'ekspor'])->assertCreated()->assertJsonPath('slug', 'pt-maju-jaya')->assertJsonPath('theme.primary', '#0b3d91');
        $this->postJson('/api/company-site', ['template' => 'jasa'])->assertStatus(422);

        $site = $this->getJson('/api/company-site')->json('site');
        $hero = collect($site['sections'])->firstWhere('type', 'hero');
        $this->assertStringEndsWith('/company-templates/export-2.jpg', $hero['image']);
        $this->assertFileExists(public_path('company-templates/export-2.jpg'));
        $this->assertFalse(collect($site['sections'])->firstWhere('type', 'testimonials')['enabled'], 'sample reviews start hidden');

        // Not public until published (preview still works for the builder).
        $this->getJson('/api/public/sites/pt-maju-jaya')->assertNotFound();
        $this->getJson('/api/public/sites/pt-maju-jaya?preview=1')->assertOk();

        $site['is_published'] = true;
        $site['sections'][0]['title'] = 'Eksportir Kopi Indonesia';
        $site['sections'][0]['link'] = 'javascript:alert(1)';
        $site['settings']['maps'] = 'Jl. Sudirman 1, Jakarta';
        $this->putJson('/api/company-site', $site)->assertOk();
        $pub = $this->getJson('/api/public/sites/pt-maju-jaya')->assertOk();
        $this->assertSame('Eksportir Kopi Indonesia', $pub->json('site.sections.0.title'));
        $this->assertNull($pub->json('site.sections.0.link'), 'only http(s), relative, #, mailto: and tel: links');
        $this->assertFalse(collect($pub->json('site.sections'))->contains('type', 'testimonials'), 'hidden blocks are not public');

        $site['theme']['style'] = 'bold';
        $this->putJson('/api/company-site', $site)->assertOk()->assertJsonPath('theme.style', 'bold');
        $site['theme']['style'] = 'neon';
        $this->putJson('/api/company-site', $site)->assertStatus(422)->assertJsonValidationErrors('theme.style');
        $site['theme']['style'] = 'bold';

        $site['sections'][] = ['id' => 'x', 'type' => 'script', 'enabled' => true];
        $this->putJson('/api/company-site', $site)->assertStatus(422);

        // Switch template keeping the blocks.
        $this->postJson('/api/company-site/template', ['template' => 'klinik', 'replace_sections' => false])->assertOk()
            ->assertJsonPath('theme.primary', '#0369a1')->assertJsonPath('sections.0.title', 'Eksportir Kopi Indonesia');
        $this->assertSame(1, CompanySite::count());
    }

    public function test_every_template_uses_known_blocks_and_existing_photos(): void
    {
        $styles = collect(CompanyTemplates::all())->pluck('theme.style');
        $this->assertSame([], $styles->diff(CompanyTemplates::STYLES)->values()->all());
        $this->assertCount(5, $styles->unique(), 'every design style is used by a template');
        foreach (CompanyTemplates::all() as $key => $t) {
            foreach ($t['sections'] as $s) {
                $this->assertContains($s['type'], CompanyTemplates::SECTION_TYPES, "{$key}: {$s['type']}");
                foreach (array_merge([$s['image'] ?? null], array_column($s['items'] ?? [], 'image')) as $img) {
                    if ($img) {
                        $this->assertFileExists(public_path(ltrim(parse_url($img, PHP_URL_PATH), '/')), "{$key}: {$img}");
                    }
                }
            }
        }
    }
}
