@extends('layouts.auth')

@section('title', 'Create account')

@section('content')
<div class="rounded-2xl bg-white p-8 shadow-xl">
    <h1 class="text-xl font-bold text-slate-800">Create account</h1>
    <p class="mt-1 text-sm text-slate-500">
        New self-registered accounts are created as department users.
    </p>

    <form method="POST" action="{{ route('register.store') }}" class="mt-6 space-y-4">
        @csrf

        <div>
            <label class="block text-sm font-medium text-slate-700">Name</label>
            <input type="text" name="name" value="{{ old('name') }}" required autofocus
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
        </div>

        <div>
            <label class="block text-sm font-medium text-slate-700">Email</label>
            <input type="email" name="email" value="{{ old('email') }}" required
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
        </div>

        <div>
            <label class="block text-sm font-medium text-slate-700">Password</label>
            <input type="password" name="password" required
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            <p class="mt-1 text-xs text-slate-500">Minimum 8 characters.</p>
        </div>

        <div>
            <label class="block text-sm font-medium text-slate-700">Confirm password</label>
            <input type="password" name="password_confirmation" required
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
        </div>

        <button type="submit"
                class="w-full rounded-lg bg-teal-600 px-4 py-2 text-sm font-medium text-white hover:bg-teal-700">
            Create account
        </button>
    </form>

    <p class="mt-4 text-center text-sm text-slate-600">
        Already have an account?
        <a href="{{ route('login') }}" class="font-medium text-teal-600 hover:underline">Sign in</a>
    </p>
</div>
@endsection