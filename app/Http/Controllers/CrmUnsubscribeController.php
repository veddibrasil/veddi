<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CrmCampaignRecipient;
use App\Models\Customer;
use App\Services\Crm\CustomerConsentService;
use App\Services\Marketing\SuppressionService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Descadastro do e-mail do CRM do restaurante, sem login (link assinado por destinatário).
 * Vale só para a loja que enviou. POST sem "action" é o One-Click (List-Unsubscribe-Post).
 */
class CrmUnsubscribeController extends Controller
{
    public function show(Request $request, int $recipient): View|Response
    {
        [$customer, $company] = $this->resolve($request, $recipient);

        if (! $customer) {
            return response()->view('crm.unsubscribe', ['invalid' => true], 403);
        }

        return view('crm.unsubscribe', [
            'invalid' => false,
            'email' => SuppressionService::mask((string) $customer->email),
            'companyName' => $company?->name ?? config('app.name'),
            'subscribed' => $customer->canReceiveEmailMarketing() && ! app(CustomerConsentService::class)->isSuppressed($customer),
            'actionUrl' => $request->fullUrl(),
            'done' => session('crm_preferences'),
        ]);
    }

    public function store(Request $request, int $recipient, CustomerConsentService $consent)
    {
        [$customer] = $this->resolve($request, $recipient);

        if (! $customer) {
            abort(403);
        }

        if ($request->input('action') === 'resubscribe') {
            try {
                $consent->optIn($customer, 'resubscribe');
            } catch (\RuntimeException $e) {
                return redirect()->to($request->fullUrl())->with('crm_preferences_error', $e->getMessage());
            }

            return redirect()->to($request->fullUrl())->with('crm_preferences', 'resubscribed');
        }

        $consent->optOut($customer, 'unsubscribe');

        if (! $request->has('action')) {
            return response('Descadastro registrado.', 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return redirect()->to($request->fullUrl())->with('crm_preferences', 'unsubscribed');
    }

    /** @return array{0: ?Customer, 1: ?Company} */
    private function resolve(Request $request, int $recipient): array
    {
        if (! $request->hasValidSignature()) {
            return [null, null];
        }

        $target = CrmCampaignRecipient::find($recipient);

        if (! $target) {
            return [null, null];
        }

        $customer = Customer::withoutGlobalScopes()
            ->where('company_id', $target->company_id)
            ->find($target->customer_id);

        return [$customer, $customer ? Company::find($target->company_id) : null];
    }
}
