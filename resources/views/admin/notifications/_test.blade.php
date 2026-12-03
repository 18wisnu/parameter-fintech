@php
    // Tujuan bawaan = diri sendiri: nomor WA di Profil, Telegram yang sudah dihubungkan, atau email akun
    $me = auth()->user();
    $mine = match ($channel) {
        'whatsapp' => $me->phone,
        'telegram' => \Illuminate\Support\Facades\DB::table('business_user')->where('business_id', $me->current_business_id)->where('user_id', $me->id)->value('telegram_chat_id'),
        'email' => $me->email,
        default => null,
    };
@endphp
<div class="mt-4 pt-4 border-t border-slate-100">
    <p class="text-xs font-semibold text-slate-600 mb-1.5">Kirim pesan uji</p>
    @if(!$isOwner)
        <p class="text-xs text-slate-400">Hanya pemilik usaha yang bisa mengirim pesan uji.</p>
    @elseif(!$ready[$channel])
        <p class="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2">Isi dan <b>simpan</b> pengaturan {{ \App\Services\Notify\Channels::LABELS[$channel] }} di atas dulu, lalu pesan uji bisa dikirim dari sini.</p>
    @else
        <form action="{{ route('admin.notifications.test', $channel) }}" method="POST" class="flex gap-2">
            @csrf
            <input name="to" required value="{{ old('to', $mine) }}" placeholder="{{ $placeholder }}" class="flex-1 min-w-0 px-3 py-2 rounded-xl border-slate-200 text-sm">
            <button class="px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold whitespace-nowrap">Kirim uji</button>
        </form>
        @if($mine)
            <p class="text-[11px] text-slate-400 mt-1">Terisi otomatis dengan {{ $channel === 'whatsapp' ? 'nomor WhatsApp' : ($channel === 'telegram' ? 'Telegram' : 'email') }} Anda.</p>
        @elseif($channel === 'whatsapp')
            <p class="text-[11px] text-slate-400 mt-1">Isi nomor WhatsApp di <a href="{{ route('profile.edit') }}" class="text-sky-700 font-semibold">Profil</a> supaya terisi otomatis.</p>
        @elseif($channel === 'telegram')
            <p class="text-[11px] text-slate-400 mt-1">Hubungkan Telegram Anda di <a href="{{ route('profile.edit') }}" class="text-sky-700 font-semibold">Profil</a> supaya terisi otomatis.</p>
        @endif
    @endif
</div>
