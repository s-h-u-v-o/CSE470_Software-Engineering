<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BioMedOps - @yield('title', 'Dashboard')</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>[x-cloak] { display: none !important; }</style>
</head>
<body class="bg-slate-50 font-sans antialiased text-slate-800">
    @php($unreadReminderCount = auth()->check() ? auth()->user()->reminders()->unread()->count() : 0)
    <div class="flex h-screen overflow-hidden">
        <!-- Sidebar -->
        <aside class="w-64 bg-slate-900 text-white flex-shrink-0 hidden md:flex flex-col">
            <div class="h-16 flex items-center justify-center border-b border-slate-800">
                <span class="text-xl font-bold tracking-wider text-teal-400">BioMedOps</span>
            </div>
            <nav class="flex-1 px-4 py-6 space-y-2 overflow-y-auto">
                <a href="{{ route('assets.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('assets.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Asset Dashboard</a>
                <a href="{{ route('readiness.dashboard') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('readiness.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Service Readiness</a>
                <a href="{{ route('reports.availability') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('reports.availability') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Availability Report</a>
                <a href="{{ route('pm.plans') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('pm.plans*', 'pm.deferrals*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">PM Plans</a>
                <a href="{{ route('pm.bookings') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('pm.bookings*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">PM Bookings</a>
                <a href="{{ route('tickets.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('tickets.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Maintenance Tickets</a>
                @if(auth()->check() && \App\Support\Role::is(auth()->user(), \App\Support\Role::STORE_KEEPER))
                    <a href="{{ route('receiving.create') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('receiving.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Receive Equipment</a>
                @endif
                <a href="{{ route('operators.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('operators.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Staffing & Roster</a>
                <a href="{{ route('warranties.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('warranties.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Warranties & AMC</a>
                <a href="{{ route('findings.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('findings.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Gap Findings</a>
                <a href="{{ route('audit.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('audit.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Audit Trail</a>
                <a href="{{ route('corrective-actions.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('corrective-actions.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Corrective Actions</a>
                <a href="{{ route('escalations.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('escalations.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Claims & Escalations</a>
                <a href="{{ route('parts.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('parts.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Spare Parts</a>
                <a href="{{ route('vendors.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('vendors.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Vendors</a>
                <a href="{{ route('expected-equipment.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('expected-equipment.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Expected Equipment</a>
                <a href="{{ route('custody-transfers.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('custody-transfers.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">Custody Transfers</a>
                <a href="{{ route('notifications.index') }}" class="flex items-center justify-between px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('notifications.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">
                    <span>Notifications</span>
                    @if($unreadReminderCount > 0)
                        <span class="rounded-full bg-rose-600 px-2 py-0.5 text-xs text-white">{{ $unreadReminderCount }}</span>
                    @endif
                </a>
            </nav>

            <div class="p-4 border-t border-slate-800 text-xs text-slate-400">
                @auth
                    <div class="font-medium text-slate-200">{{ auth()->user()->name }}</div>
                    <div class="capitalize text-teal-400">{{ str_replace('_', ' ', auth()->user()->role ?? 'user') }}</div>
                    <form method="POST" action="{{ route('logout') }}" class="mt-3">
                        @csrf
                        <button type="submit" class="w-full rounded-md bg-slate-800 hover:bg-slate-700 py-1.5 text-slate-300">Log out</button>
                    </form>
                @else
                    <p>Not signed in</p>
                @endauth
            </div>
        </aside>

        <!-- Main Content -->
        <div class="flex-1 flex flex-col overflow-y-auto">
            <header class="h-16 bg-white border-b border-slate-200 flex items-center justify-between px-8 shadow-sm">
                <h1 class="text-xl font-semibold text-slate-800">@yield('header', 'Dashboard')</h1>
                @auth
                    <div class="flex items-center gap-4">
                        <a href="{{ route('notifications.index') }}" class="text-sm font-medium text-teal-800 hover:underline">
                            Notifications
                            @if($unreadReminderCount > 0)
                                <span class="ml-1 rounded-full bg-rose-600 px-2 py-0.5 text-xs text-white">{{ $unreadReminderCount }}</span>
                            @endif
                        </a>
                        <span class="text-sm text-slate-500">{{ auth()->user()->email }}</span>
                    </div>
                @endauth
            </header>
            <main class="p-8">
                @if(session('success'))
                    <div class="mb-6 p-4 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-lg">{{ session('success') }}</div>
                @endif
                @if(session('error'))
                    <div class="mb-6 p-4 bg-rose-50 border border-rose-200 text-rose-700 rounded-lg">{{ session('error') }}</div>
                @endif
                @if($errors->any())
                    <div class="mb-6 p-4 bg-rose-50 border border-rose-200 text-rose-700 rounded-lg">
                        <ul class="list-disc pl-5 text-sm">
                            @foreach($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @yield('content')
            </main>
        </div>
    </div>
</body>
</html>