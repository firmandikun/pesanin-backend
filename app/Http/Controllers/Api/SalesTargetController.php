<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\SalesTargets;
use Illuminate\Http\Request;

/** Dashboard → Target bulan ini: read the current month's target with its pacing, or set it. */
class SalesTargetController extends Controller
{
    public function show(Request $request)
    {
        return SalesTargets::pace($request->user());
    }

    public function update(Request $request)
    {
        $d = $request->validate([
            'revenue_target' => 'nullable|integer|min:0|max:100000000000',
            'profit_target' => 'nullable|integer|min:0|max:100000000000',
        ]);

        return SalesTargets::save($request->user(), $d['revenue_target'] ?? null, $d['profit_target'] ?? null);
    }
}
