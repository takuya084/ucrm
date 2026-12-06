<?php
namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingExperience;
use App\Services\Billing\BillingPractice;
use Inertia\Inertia;

/**
 * The signed-in user's own billing experience (handoff phase 6-2).
 * Never accepts a user id: managers and other staff cannot read anyone else's record.
 */
class BillingExperienceController extends Controller
{
    public function index(BillingExperience $experience)
    {
        $this->facilityId(); // Same staff requirement as every billing page.

        return Inertia::render('Billing/Experience/Index', [
            'experience' => $experience->forUser((int) auth()->id()),
            'guide' => ['ui' => BillingPractice::ui()],
        ]);
    }
}
