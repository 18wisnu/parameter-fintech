@if($isOwner && $ready[$channel])
<form action="{{ route('admin.notifications.test', $channel) }}" method="POST" class="mt-4 pt-4 border-t border-slate-100 flex gap-2">
    @csrf
    <input name="to" required placeholder="{{ $placeholder }}" class="flex-1 min-w-0 px-3 py-2 rounded-xl border-slate-200 text-sm">
    <button class="px-3 py-2 rounded-xl border border-slate-200 text-sm font-semibold text-slate-600 hover:bg-slate-50 whitespace-nowrap">Kirim uji</button>
</form>
@endif
