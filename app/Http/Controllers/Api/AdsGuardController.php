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
