<?php
namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\BillingExperience;
use App\Services\Billing\BillingPractice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * The signed-in user's own billing tutorial and experience (handoff phase 6-2).
 * Never accepts a user id: managers and other staff cannot read or change anyone else's record.
 */
class BillingExperienceController extends Controller
{
    public function index(Request $request, BillingExperience $experience)
    {
        $this->facilityId(); // Same staff requirement as every billing page.

        $scenario = $request->query('scenario');

        return Inertia::render('Billing/Experience/Index', [
            'flowGuide' => ['ui'=>array_filter(\App\Services\Billing\BillingGuide::all()['ui'],
                fn($name)=>str_starts_with($name,'flow_') || in_array($name,['sheet_warn','stage_short','ui_670ec25af8'],true),ARRAY_FILTER_USE_KEY)],
            'experience' => $experience->forUser((int) auth()->id()),
            'openScenario' => is_string($scenario) && array_key_exists($scenario, BillingPractice::scenarios()) ? $scenario : null,
            'guide' => ['ui' => BillingPractice::ui()],
            'decisions' => BillingPractice::decisions(),
        ]);
    }

    /** The user marks (or unmarks) a tutorial scenario as learned. Only their own setting changes. */
    public function check(Request $request, BillingExperience $experience)
    {
        $this->facilityId();
        $input = $request->validate(['scenario' => ['required', 'string', Rule::in(array_keys(BillingPractice::scenarios()))], 'checked' => ['required', 'boolean']]);
        abort_unless(Schema::hasColumn('users', 'billing_practice_checks'), 409);
        $user = $request->user();
        $checked = collect($experience->checked((int) $user->id))->reject(fn ($key) => $key === $input['scenario']);
        if ($input['checked']) $checked->push($input['scenario']);
        $user->forceFill(['billing_practice_checks' => json_encode($checked->values()->all())])->save();

        return back();
    }
}
