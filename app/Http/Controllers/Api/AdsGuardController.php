<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AdsGuard;
use App\Support\Shopee\ShopeeException;
use Illuminate\Http\Request;

/** Marketplace → Iklan → Penjaga Iklan: break-even check per ad, and pause / resume / raise ROAS target. */
class AdsGuardController extends Controller
{
    public function index(Request $request)
    {
        $d = $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $days = $request->integer('days') ?: null;

        return AdsGuard::evaluate($request->user(), in_array($days, [3, 7, 14, 30], true) ? $days : null,
            ! empty($d['from']) && ! empty($d['to']) ? $d['from'] : null, ! empty($d['from']) && ! empty($d['to']) ? $d['to'] : null);
    }

    /**
     * Aksi massal dari tabel iklan: jeda / lanjutkan / modal harian / target ROAS untuk banyak iklan sekaligus.
     * One Shopee call per ad, so at most 50 ads per request (the page sends bigger selections in chunks). Ads that
     * can't take the action (already paused, store-wide auto ad) are skipped instead of sent, so they don't use up
     * Shopee's daily action limit. Each ad's result is returned; one failure never stops the others.
     */
    public function bulk(Request $request)
    {
        $d = $request->validate([
            'ids' => 'required|array|min:1|max:50',
            'ids.*' => 'integer',
            'action' => 'required|in:pause,resume,change_roas_target,change_budget',
            'target' => 'required_if:action,change_roas_target|nullable|numeric|min:0.5|max:100',
            'budget' => ['required_if:action,change_budget', 'nullable', 'integer', 'max:1000000000', fn ($a, $v, $fail) => $v > 0 && $v < 25000 ? $fail('Modal harian minimal Rp25.000 (atau 0 untuk tak terbatas).') : null],
        ]);
        @set_time_limit(180);
        $campaigns = \App\Models\ShopeeAdCampaign::whereIn('id', $d['ids'])
            ->whereIn('marketplace_shop_id', \App\Models\MarketplaceShop::where('user_id', $request->user()->id)->pluck('id'))->get()->keyBy('id');
        $results = [];
        foreach (array_unique($d['ids']) as $id) {
            $c = $campaigns[$id] ?? null;
            $skip = match (true) {
                ! $c => 'Iklan tidak ditemukan.',
                in_array($c->ad_type, ['auto', 'shop_auto'], true) => 'Iklan Produk Otomatis hanya bisa diubah di Seller Centre.',
                $d['action'] === 'pause' && $c->status !== 'ongoing' => 'Sudah tidak berjalan.',
                $d['action'] === 'resume' && $c->status !== 'paused' => 'Tidak sedang dijeda.',
                default => null,
            };
            if ($skip) {
                $results[] = ['id' => $id, 'ok' => false, 'skipped' => true, 'error' => $skip];

                continue;
            }
            try {
                $c = AdsGuard::act($request->user(), $id, $d['action'], isset($d['target']) ? (float) $d['target'] : null, isset($d['budget']) ? (int) $d['budget'] : null);
                $results[] = ['id' => $id, 'ok' => true, 'status' => $c->status, 'budget' => $c->budget, 'roas_target' => $c->roas_target ? (float) $c->roas_target : null];
            } catch (ShopeeException $e) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => 'Shopee menolak: '.$e->getMessage()];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $results[] = ['id' => $id, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return [
            'results' => $results,
            'ok' => count(array_filter($results, fn ($r) => $r['ok'])),
            'skipped' => count(array_filter($results, fn ($r) => ! empty($r['skipped']))),
            'failed' => count(array_filter($results, fn ($r) => ! $r['ok'] && empty($r['skipped']))),
        ];
    }

    public function action(Request $request, int $campaign)
    {
        $d = $request->validate([
            'action' => 'required|in:pause,resume,change_roas_target,change_budget',
            'target' => 'required_if:action,change_roas_target|nullable|numeric|min:0.5|max:100',
            // Modal harian: 0 = tak terbatas, otherwise at least Shopee's minimum (same as when creating an ad).
            'budget' => ['required_if:action,change_budget', 'nullable', 'integer', 'max:1000000000', fn ($a, $v, $fail) => $v > 0 && $v < 25000 ? $fail('Modal harian minimal Rp25.000 (atau 0 untuk tak terbatas).') : null],
        ]);
        try {
            $c = AdsGuard::act($request->user(), $campaign, $d['action'], isset($d['target']) ? (float) $d['target'] : null, isset($d['budget']) ? (int) $d['budget'] : null);
        } catch (ShopeeException $e) {
            abort(422, 'Shopee menolak perubahan iklan: '.$e->getMessage());
        }

        return ['id' => $c->id, 'status' => $c->status, 'roas_target' => $c->roas_target ? (float) $c->roas_target : null, 'budget' => $c->budget];
    }
}
