<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\CompanySite;
use App\Support\CompanyTemplates;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Web Company: the seller builds a company-profile website from a template; visitors see it at /web/{slug}. */
class CompanySiteController extends Controller
{
    public function show(Request $request)
    {
        $site = CompanySite::where('user_id', $request->user()->id)->first();

        return [
            'site' => $site,
            'url' => $site ? rtrim(config('app.frontend_url'), '/')."/web/{$site->slug}" : null,
            'templates' => collect(CompanyTemplates::all())->map(fn ($t, $k) => [
                'key' => $k, 'name' => $t['name'], 'description' => $t['description'], 'theme' => $t['theme'],
                'image' => collect($t['sections'])->firstWhere('type', 'hero')['image'] ?? null,
            ])->values(),
            'fonts' => CompanyTemplates::FONTS,
            'styles' => CompanyTemplates::STYLES,
            'section_types' => CompanyTemplates::SECTION_TYPES,
        ];
    }

    public function store(Request $request)
    {
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(CompanyTemplates::all()))]]);
        abort_if(CompanySite::where('user_id', $request->user()->id)->exists(), 422, 'Website sudah dibuat.');
        $site = CompanyTemplates::make($request->user(), $data['template']);
        ActivityLog::record($request->user(), 'company_site.create', "Membuat Web Company {$site->name}");

        return response()->json($site, 201);
    }

    public function template(Request $request)
    {
        $data = $request->validate(['template' => ['required', Rule::in(array_keys(CompanyTemplates::all()))], 'replace_sections' => 'boolean']);
        $site = CompanySite::where('user_id', $request->user()->id)->firstOrFail();
        CompanyTemplates::apply($site, $data['template'], $data['replace_sections'] ?? true)->save();

        return $site;
    }

    public function update(Request $request)
    {
        $site = CompanySite::where('user_id', $request->user()->id)->firstOrFail();
        $color = ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'];
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'slug' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('company_sites', 'slug')->ignore($site->id)],
            'is_published' => 'boolean',
            'theme' => 'required|array',
            'theme.primary' => $color, 'theme.accent' => $color, 'theme.background' => $color, 'theme.surface' => $color, 'theme.text' => $color,
            'theme.font' => ['nullable', Rule::in(CompanyTemplates::FONTS)],
            'theme.heading_font' => ['nullable', Rule::in(CompanyTemplates::FONTS)],
            'theme.radius' => 'nullable|in:none,md,lg,full',
            'theme.style' => ['nullable', Rule::in(CompanyTemplates::STYLES)],
            'sections' => 'present|array|max:40',
            'sections.*.id' => 'required|string|max:20',
            'sections.*.type' => ['required', Rule::in(CompanyTemplates::SECTION_TYPES)],
            'sections.*.enabled' => 'boolean',
            'settings' => 'required|array',
            'settings.tagline' => 'nullable|string|max:160',
            'settings.logo' => 'nullable|url|max:500',
            'settings.whatsapp' => ['nullable', 'string', 'max:30', 'regex:/^[0-9+\s-]{8,20}$/'],
            'settings.phone' => 'nullable|string|max:30',
            'settings.email' => 'nullable|email|max:150',
            'settings.address' => 'nullable|string|max:300',
            'settings.maps' => 'nullable|string|max:1000',
            'settings.hours' => 'nullable|string|max:300',
            'settings.instagram' => 'nullable|string|max:120',
            'settings.facebook' => 'nullable|string|max:120',
            'settings.linkedin' => 'nullable|string|max:160',
            'settings.tiktok' => 'nullable|string|max:120',
            'settings.youtube' => 'nullable|string|max:160',
            'settings.floating_whatsapp' => 'boolean',
            'settings.seo_description' => 'nullable|string|max:300',
        ], ['slug.regex' => 'Alamat website hanya huruf kecil, angka, dan tanda strip.', 'slug.unique' => 'Alamat website ini sudah dipakai.']);

        $data['sections'] = array_map(fn ($s) => self::cleanSection($s), $request->input('sections', []));
        $site->fill($data)->save();
        ActivityLog::record($request->user(), 'company_site.update', "Mengubah Web Company {$site->name}");

        return $site;
    }

    /** Public website. Unpublished sites only show with ?preview=1 (the builder's live preview). */
    public function publicShow(Request $request, string $slug)
    {
        $site = CompanySite::with('user')->where('slug', $slug)->firstOrFail();
        $preview = $request->boolean('preview');
        abort_unless($site->is_published || $preview, 404);
        if ($site->is_published && ! $preview) {
            $site->increment('views');
        }

        return [
            'site' => [
                'name' => $site->name, 'slug' => $site->slug, 'template' => $site->template, 'theme' => $site->theme,
                'sections' => array_values(array_filter($site->sections ?? [], fn ($s) => $s['enabled'] ?? true)),
                'settings' => $site->settings ?? [], 'published' => $site->is_published,
            ],
            'global_pixels' => \App\Models\TrackingPixel::globalFor($site->user),
            'watermark' => ! \App\Support\Plans::hasFeature($site->user, 'no_watermark'),
        ];
    }

    /** Block content is free-form per type: plain strings, colors and lists of a sane size. */
    private static function cleanSection(array $s): array
    {
        $str = fn ($v, $max = 300) => is_scalar($v) ? mb_substr(trim((string) $v), 0, $max) : null;
        $color = fn ($v) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? $v : null;
        $url = fn ($v) => is_string($v) && preg_match('#^(https?://|/|\#|mailto:|tel:)#', trim($v)) ? mb_substr(trim($v), 0, 500) : null;
        $out = ['id' => $str($s['id'] ?? '', 20), 'type' => $s['type'], 'enabled' => (bool) ($s['enabled'] ?? true)];
        foreach (['title' => 200, 'subtitle' => 200, 'text' => 4000, 'button' => 40, 'button2' => 40, 'nav' => 30] as $k => $max) {
            if (array_key_exists($k, $s)) {
                $out[$k] = $str($s[$k], $max);
            }
        }
        foreach (['image', 'link', 'link2', 'video'] as $k) {
            if (! empty($s[$k])) {
                $out[$k] = $url($s[$k]);
            }
        }
        if (isset($s['layout']) && in_array($s['layout'], ['split', 'full', 'center'], true)) {
            $out['layout'] = $s['layout'];
        }
        if (isset($s['align']) && in_array($s['align'], ['left', 'center'], true)) {
            $out['align'] = $s['align'];
        }
        if ($c = $color($s['background'] ?? null)) {
            $out['background'] = $c;
        }
        if (isset($s['reverse'])) {
            $out['reverse'] = (bool) $s['reverse'];
        }
        if (isset($s['items']) && is_array($s['items'])) {
            $out['items'] = array_values(array_map(fn ($i) => is_array($i) ? array_filter([
                'icon' => $str($i['icon'] ?? null, 20), 'title' => $str($i['title'] ?? null, 160), 'text' => $str($i['text'] ?? null, 800),
                'name' => $str($i['name'] ?? null, 100), 'q' => $str($i['q'] ?? null, 200), 'a' => $str($i['a'] ?? null, 1500),
                'image' => ! empty($i['image']) ? $url($i['image']) : null, 'link' => ! empty($i['link']) ? $url($i['link']) : null,
                'rating' => isset($i['rating']) ? max(1, min(5, (int) $i['rating'])) : null,
            ], fn ($v) => $v !== null && $v !== '') : [], array_slice($s['items'], 0, 24)));
        }

        return $out;
    }
}
