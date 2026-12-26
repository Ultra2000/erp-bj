<?php

namespace App\Http\Controllers;

use App\Models\Quote;
use Illuminate\Http\Request;

class PublicQuoteController extends Controller
{
    public function show(string $token)
    {
        return view('public.quote', ['quote' => $this->find($token)->load(['customer', 'items.product', 'company'])]);
    }

    public function accept(string $token)
    {
        return $this->answer($token, function (Quote $quote) {
            $quote->accept();

            return 'Merci ! Votre accord est enregistré. ' . $quote->company->name . ' va vous recontacter.';
        });
    }

    public function reject(Request $request, string $token)
    {
        $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        return $this->answer($token, function (Quote $quote) use ($request) {
            $quote->reject($request->input('reason'));

            return 'Merci de votre retour. Nous prenons note de votre refus.';
        });
    }

    /** Une seule réponse possible, tant que le devis est envoyé et encore valable. */
    protected function answer(string $token, \Closure $record)
    {
        $quote = $this->find($token);
        $back = redirect()->route('public.quote.show', $token);

        return match ($quote->shown_status) {
            'sent' => $back->with('success', $record($quote)),
            'expired' => $back->with('error', 'Ce devis a expiré.'),
            default => $back->with('error', 'Ce devis n’attend plus de réponse.'),
        };
    }

    protected function find(string $token): Quote
    {
        return Quote::withoutGlobalScopes()->where('public_token', $token)->firstOrFail();
    }
}
