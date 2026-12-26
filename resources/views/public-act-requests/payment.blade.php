<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Paiement de la demande</title>
    @php
        $useVite = file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot'));
    @endphp
    @if($useVite)
        @vite(['resources/css/app.css'])
    @else
        <script src="{{ asset('vendor/tailwind/tailwind.js') }}"></script>
    @endif
</head>
<body class="min-h-screen bg-gradient-to-br from-cyan-50 via-sky-50 to-indigo-100 text-slate-800">
    <main class="max-w-2xl mx-auto px-4 py-8 md:px-6 space-y-5">
        <section class="rounded-2xl border border-cyan-100 bg-gradient-to-r from-[#059669] via-[#0d9488] to-[#0891b2] shadow-lg p-6 text-white">
            <p class="text-emerald-100 text-xs mb-1">Paiement requis</p>
            <h1 class="text-2xl font-bold">{{ $requestedAct->document_name }}</h1>
            <p class="text-sm text-emerald-50 mt-2">
                Montant à payer :
                <span class="font-bold">{{ number_format($submission->payableAmount(), 0, ',', ' ') }} FCFA</span>
            </p>
            @if((int) ($submission->copies ?? 1) > 1)
                <p class="text-xs text-emerald-100 mt-1">
                    {{ (int) $submission->copies }} copies × {{ number_format((float) ($submission->unit_amount ?? $requestedAct->amount), 0, ',', ' ') }} FCFA
                </p>
            @endif
        </section>

        <div class="bg-white/95 backdrop-blur rounded-2xl border border-emerald-100 shadow-sm p-6 space-y-4">
            <p class="text-xs text-gray-500">
                Numéro de traitement : <strong>{{ $submission->tracking_number }}</strong>
            </p>

            @if($configs->isEmpty())
                <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                    Aucun moyen de paiement mobile money n'est actuellement disponible pour cette administration.
                    Merci de contacter l'administration concernée, ou de réessayer plus tard.
                </div>
            @else
                <div id="mm-error" class="hidden rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"></div>

                {{-- Étape 1 : formulaire de paiement --}}
                <form id="mm-payment-form" method="POST"
                    action="{{ route('public.act-requests.payment.initiate', $submission->tracking_token) }}"
                    class="space-y-4 {{ $pendingTransaction ? 'hidden' : '' }}">
                    @csrf
                    @if($configs->count() > 1)
                    <div>
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Moyen de paiement</label>
                        <div class="space-y-2">
                            @foreach($configs as $cfg)
                            <label class="flex items-center gap-2 border border-gray-200 rounded-xl px-4 py-3 text-sm cursor-pointer hover:border-emerald-300">
                                <input type="radio" name="provider_config_id" value="{{ $cfg->id }}" data-redirect="{{ \App\Services\Payments\MobileMoneyGatewayFactory::usesRedirect($cfg->provider) ? '1' : '0' }}" {{ $loop->first ? 'checked' : '' }} class="text-emerald-600 focus:ring-emerald-400">
                                @if($cfg->logo_url)<img src="{{ $cfg->logo_url }}" alt="" class="h-7 w-7 rounded object-contain">@endif
                                {{ $cfg->provider_label }}
                            </label>
                            @endforeach
                        </div>
                    </div>
                    @else
                    <input type="hidden" name="provider_config_id" value="{{ $configs->first()->id }}" data-redirect="{{ \App\Services\Payments\MobileMoneyGatewayFactory::usesRedirect($configs->first()->provider) ? '1' : '0' }}">
                    <p class="text-sm text-gray-600 flex items-center gap-2">
                        @if($configs->first()->logo_url)<img src="{{ $configs->first()->logo_url }}" alt="" class="h-8 w-8 rounded object-contain">@endif
                        <span>Moyen de paiement : <strong>{{ $configs->first()->provider_label }}</strong></span>
                    </p>
                    @endif

                    <div id="mm-phone-block">
                        <label class="block text-xs font-semibold text-gray-700 mb-1">Numéro Mobile Money</label>
                        <input type="tel" name="phone" placeholder="Ex: 07 XX XX XX XX"
                            value="{{ $submission->applicant_phone }}"
                            class="w-full border border-gray-300 rounded-xl px-4 py-3 text-sm placeholder:text-gray-400 focus:ring-2 focus:ring-emerald-300 focus:border-emerald-400 outline-none">
                        <p class="text-[11px] text-gray-500 mt-1">Vous recevrez une demande de confirmation (USSD) sur ce numéro.</p>
                    </div>

                    <button type="submit" id="mm-pay-btn"
                        class="w-full bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold py-3 rounded-xl transition">
                        Payer {{ number_format($submission->payableAmount(), 0, ',', ' ') }} FCFA
                    </button>
                </form>

                {{-- Étape 2 : attente de confirmation --}}
                <div id="mm-waiting" class="{{ $pendingTransaction ? '' : 'hidden' }} space-y-3 text-center py-6">
                    <div class="inline-flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100">
                        <i class="fas fa-spinner fa-spin text-emerald-600 text-xl"></i>
                    </div>
                    <p class="text-sm font-semibold text-gray-800">Confirmation en attente</p>
                    <p class="text-xs text-gray-500">
                        Une demande a été envoyée sur votre téléphone. Validez-la (code USSD) pour finaliser votre demande.
                    </p>
                    @if($pendingTransaction && $pendingTransaction->redirect_url)
                    <a href="{{ $pendingTransaction->redirect_url }}" class="inline-block text-xs font-semibold text-emerald-700 underline">Reprendre le paiement sur la page du fournisseur</a>
                    @endif
                    <a id="mm-resume-link" href="#" class="hidden text-xs font-semibold text-emerald-700 underline">Reprendre le paiement sur la page du fournisseur</a>
                </div>

                {{-- Étape 3 : succès --}}
                <div id="mm-success" class="hidden space-y-3 text-center py-6">
                    <div class="inline-flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100">
                        <i class="fas fa-check text-emerald-600 text-xl"></i>
                    </div>
                    <p class="text-sm font-semibold text-gray-800">Paiement confirmé</p>
                    <p class="text-xs text-gray-500">Votre demande est maintenant prise en compte. Redirection...</p>
                </div>
            @endif
        </div>

        <a href="{{ route('public.act-requests.track', $submission->tracking_token) }}"
           class="block text-center text-xs font-semibold text-emerald-700 hover:underline">
            Suivre ma demande
        </a>
    </main>

<script>
const MM_STATUS_URL_BASE = @json(url('/api/mobile-money/status'));
const MM_TRACK_URL = @json(route('public.act-requests.track', $submission->tracking_token));
const MM_PENDING_TRANSACTION_ID = @json($pendingTransaction->id ?? null);

(function () {
    var form = document.getElementById('mm-payment-form');
    var waiting = document.getElementById('mm-waiting');
    var success = document.getElementById('mm-success');
    var errorBox = document.getElementById('mm-error');
    var payBtn = document.getElementById('mm-pay-btn');
    if (payBtn) payBtn.setAttribute('data-label', payBtn.textContent.trim());
    var pollTimer = null;
    var phoneBlock = document.getElementById('mm-phone-block');
    var phoneInput = form ? form.querySelector('[name=phone]') : null;

    function selectedIsRedirect() {
        var checked = form ? (form.querySelector('[name=provider_config_id]:checked') || form.querySelector('input[type=hidden][name=provider_config_id]')) : null;
        return !!checked && checked.getAttribute('data-redirect') === '1';
    }
    function syncPhone() {
        if (!phoneBlock) return;
        var redirect = selectedIsRedirect();
        phoneBlock.classList.toggle('hidden', redirect);
        if (phoneInput) phoneInput.required = !redirect;
        payBtn.textContent = redirect ? 'Payer sur la page du fournisseur' : payBtn.getAttribute('data-label');
    }

    function showError(msg) {
        errorBox.textContent = msg;
        errorBox.classList.remove('hidden');
    }

    function startPolling(transactionId) {
        var statusUrl = MM_STATUS_URL_BASE + '/' + transactionId;
        pollTimer = setInterval(function () {
            fetch(statusUrl, { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.status === 'successful') {
                        clearInterval(pollTimer);
                        waiting.classList.add('hidden');
                        success.classList.remove('hidden');
                        setTimeout(function () {
                            window.location.href = MM_TRACK_URL;
                        }, 2000);
                    } else if (data.status === 'failed') {
                        clearInterval(pollTimer);
                        waiting.classList.add('hidden');
                        form.classList.remove('hidden');
                        showError(data.reason || 'Le paiement a échoué ou a été annulé. Vous pouvez réessayer.');
                    }
                })
                .catch(function () { /* silencieux, on continue de sonder */ });
        }, 3000);
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            errorBox.classList.add('hidden');
            payBtn.disabled = true;
            payBtn.textContent = 'Envoi en cours...';

            var formData = new FormData(form);
            fetch(form.action, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': formData.get('_token'),
                    'Accept': 'application/json',
                },
                body: formData,
            })
                .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
                .then(function (res) {
                    if (!res.data.ok) {
                        payBtn.disabled = false;
                        payBtn.textContent = 'Réessayer';
                        showError(res.data.message || 'Une erreur est survenue.');
                        return;
                    }
                    if (res.data.redirect_url) {
                        // Orange Money / Wave : le paiement se fait sur la page du fournisseur.
                        var resume = document.getElementById('mm-resume-link');
                        if (resume) { resume.href = res.data.redirect_url; resume.classList.remove('hidden'); }
                        form.classList.add('hidden');
                        waiting.classList.remove('hidden');
                        startPolling(res.data.transaction_id);
                        window.location.href = res.data.redirect_url;
                        return;
                    }
                    form.classList.add('hidden');
                    waiting.classList.remove('hidden');
                    startPolling(res.data.transaction_id);
                })
                .catch(function () {
                    payBtn.disabled = false;
                    payBtn.textContent = 'Réessayer';
                    showError('Erreur réseau. Veuillez réessayer.');
                });
        });
    }

    if (form) {
        form.querySelectorAll('[name=provider_config_id]').forEach(function (r) { r.addEventListener('change', syncPhone); });
        syncPhone();
    }

    if (MM_PENDING_TRANSACTION_ID) {
        startPolling(MM_PENDING_TRANSACTION_ID);
    }
})();
</script>
</body>
</html>
