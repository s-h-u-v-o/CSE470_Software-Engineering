{{-- Development only, until login exists. The server still enforces every role rule. --}}
@guest
    <select name="acting_user_id" class="rounded-lg border border-slate-300 text-sm px-2 py-1.5" title="Acting as (development only)" required>
        @foreach($users as $u)
            <option value="{{ $u->id }}" @selected(old('acting_user_id') == $u->id)>{{ $u->name }} ({{ str_replace('_', ' ', $u->role) }})</option>
        @endforeach
    </select>
@endguest
