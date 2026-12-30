<?php

namespace App\Http\Controllers;

use App\Services\Billing\{BillingFlow, BillingGuide};
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ManualController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $stages = [];
        if (in_array($request->user()->staff?->role, ['admin','leader'], true)) {
            $guide = BillingGuide::all();
            foreach (BillingFlow::STAGES as $key) {
                $stages[$key] = $guide['stages'][$key]['title'];
            }
        }
        return Inertia::render('Manual', ['stages'=>$stages]);
    }
}
