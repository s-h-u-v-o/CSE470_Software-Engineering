@extends('layouts.auth')

@section('title', 'Sign in')

@section('content')
<div class="rounded-2xl bg-white p-8 shadow-xl">
    <h1 class="text-xl font-bold text-slate-800">Sign in</h1>
    <p class="mt-1 text-sm text-slate-500">Use your BioMedOps account.</p>

    <form method="POST" action="{{ route('login.store') }}" class="mt-6 space-y-4">
        @csrf

        <div>
            <label class="block text-sm font-medium text-slate-700">Email</label>
            <input type="email" name="email" value="{{ old('email') }}" required autofocus
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
        </div>

        <div>
            <label class="block text-sm font-medium text-slate-700">Password</label>
            <input type="password" name="password" required
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
        </div>

        <label class="flex items-center gap-2 text-sm text-slate-600">
            <input type="checkbox" name="remember" value="1" class="rounded border-slate-300">
            Remember me
        </label>

        <button type="submit"
                class="w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">
            Sign in
        </button>
    </form>

    <p class="mt-4 text-center text-sm text-slate-600">
        No account?
        <a href="{{ route('register') }}" class="font-medium text-teal-600 hover:underline">Create one</a>
    </p>

    <div class="mt-6 rounded-lg bg-slate-50 p-4 text-xs text-slate-600">
        <div class="font-semibold text-slate-700">Demo accounts (password: <code>password</code>)</div>
        <div class="mt-2 space-y-1">
            <div><strong>Admin:</strong> admin@biomedops.com</div>
            <div><strong>Supervisor:</strong> supervisor@biomedops.com</div>
            <div><strong>Biomed engineer:</strong> engineer@biomedops.com</div>
            <div><strong>Store keeper:</strong> storekeeper@biomedops.com</div>
            <div><strong>Auditor:</strong> auditor@biomedops.com</div>
            <div><strong>Operator (dept user):</strong> operator@biomedops.com</div>
            <div><strong>Unrostered operator:</strong> unrostered@biomedops.com</div>
        </div>
    </div>
</div>
@endsection