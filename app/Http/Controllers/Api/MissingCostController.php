<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Support\MissingCost;
use Illuminate\Http\Request;

/** Dashboard "pesanan berisi produk tanpa HPP": the products behind it, with HPP and SKU to fill in place. */
class MissingCostController extends Controller
{
    public function index(Request $request)
    {
        $days = in_array($request->integer('days', 1), [1, 7, 30, 90], true) ? $request->integer('days', 1) : 1;
        [$from, $to] = \App\Support\Dates::lastDays($days);

        return MissingCost::rows($request->user(), $from, $to) + ['days' => $days];
    }

    public function save(Request $request)
    {
        $items = MissingCost::validate($request->all());
        $res = MissingCost::save($request->user(), $items);
        if ($res['saved'] || $res['skus']) {
            ActivityLog::record($request->user(), 'listing.cost', "Mengisi HPP {$res['saved']} produk".($res['skus'] ? " dan SKU {$res['skus']} listing" : '').' dari dashboard');
        }

        return $res;
    }
}
