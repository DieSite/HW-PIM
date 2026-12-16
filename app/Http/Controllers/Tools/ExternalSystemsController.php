<?php

namespace App\Http\Controllers\Tools;

use App\Http\Controllers\Controller;
use App\Services\ExternalSystems\ExternalSystemsOverview;
use Illuminate\View\View;

/**
 * Tools → Externe koppelingen: how the PIM's connections with Bol.com,
 * WooCommerce, Brinker, Eurogros and the other external systems are doing.
 */
class ExternalSystemsController extends Controller
{
    public function index(ExternalSystemsOverview $overview): View
    {
        return view('admin::tools.external-systems', [
            'systems'  => $overview->systems(),
            'overview' => $overview,
        ]);
    }
}
