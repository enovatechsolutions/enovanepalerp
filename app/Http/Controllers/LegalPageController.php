<?php

namespace App\Http\Controllers;

use App\Models\CloudSetting;
use App\Services\CloudPlan;
use Illuminate\Contracts\View\View;

/**
 * What people agree to before they create a company on a cloud server.
 */
class LegalPageController extends Controller
{
    public function __construct(private readonly CloudPlan $cloudPlan) {}

    public function terms(): View
    {
        return $this->page('legal.terms');
    }

    public function privacy(): View
    {
        return $this->page('legal.privacy');
    }

    private function page(string $view): View
    {
        abort_unless($this->cloudPlan->isOn(), 404);
        $settings = CloudSetting::current();

        return view($view, [
            'operator' => $settings->operator_name ?? config('app.name'),
            'email' => $settings->contact_email,
            'trialDays' => config('cloud.trial_days'),
        ]);
    }
}
