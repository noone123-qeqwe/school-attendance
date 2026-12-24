<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\PolicyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PolicyController extends Controller
{
    protected PolicyService $policyService;

    public function __construct(PolicyService $policyService)
    {
        $this->policyService = $policyService;
    }

    /**
     * Show policy editor page for administrators
     */
    public function edit()
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $privacy = $this->policyService->getPrivacyPolicy();
        $terms = $this->policyService->getTermsAndConditions();

        return view('admin.policies.edit', compact('privacy', 'terms'));
    }

    /**
     * Update policies
     */
    public function update(Request $request)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $validatedType = $request->validate([
            'policy_type' => 'required|in:privacy,terms',
        ]);
        $type = $validatedType['policy_type'];

        if ($type === 'privacy') {
            $validated = $request->validate([
                'privacy_content'        => 'required|string|min:50|max:100000',
                'privacy_version'        => 'required|string|max:20',
                'privacy_effective_date' => 'required|date',
            ]);

            $this->policyService->updatePrivacyPolicy(
                $validated['privacy_content'],
                trim($validated['privacy_version']),
                $validated['privacy_effective_date']
            );

            activity('security')
                ->causedBy(Auth::user())
                ->withProperties([
                    'policy_type' => 'privacy',
                    'version' => trim($validated['privacy_version']),
                    'effective_date' => $validated['privacy_effective_date'],
                    'ip' => $request->ip(),
                ])
                ->log('Updated Privacy Notice policy');

            return redirect()->route('admin.policies.edit', ['tab' => 'privacy'])
                ->with('success', 'Privacy Notice updated and published successfully!');
        }

        $validated = $request->validate([
            'terms_content'        => 'required|string|min:50|max:100000',
            'terms_version'        => 'required|string|max:20',
            'terms_effective_date' => 'required|date',
        ]);

        $this->policyService->updateTermsAndConditions(
            $validated['terms_content'],
            trim($validated['terms_version']),
            $validated['terms_effective_date']
        );

        activity('security')
            ->causedBy(Auth::user())
            ->withProperties([
                'policy_type' => 'terms',
                'version' => trim($validated['terms_version']),
                'effective_date' => $validated['terms_effective_date'],
                'ip' => $request->ip(),
            ])
            ->log('Updated Terms & Conditions policy');

        return redirect()->route('admin.policies.edit', ['tab' => 'terms'])
            ->with('success', 'Terms & Conditions updated and published successfully!');
    }

    /**
     * Reset policy to system default
     */
    public function reset(Request $request)
    {
        abort_if(!Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $validated = $request->validate([
            'type' => 'required|in:privacy,terms',
        ]);
        $type = $validated['type'];
        $this->policyService->resetToDefaults($type);

        activity('security')
            ->causedBy(Auth::user())
            ->withProperties([
                'policy_type' => $type,
                'ip' => $request->ip(),
            ])
            ->log('Reset legal policy to system defaults');

        return redirect()->route('admin.policies.edit', ['tab' => $type])
            ->with('success', 'Policy content reset to system defaults.');
    }
}
