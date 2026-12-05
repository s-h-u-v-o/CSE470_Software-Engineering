<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>BioMedOps - @yield('title', 'Dashboard')</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>
        [x-cloak] { display: none !important; }
    </style>
</head>
<body class="bg-slate-50 font-sans antialiased text-slate-800">
    <div class="flex h-screen overflow-hidden">
        <!-- Sidebar -->
        <aside class="w-64 bg-slate-900 text-white flex-shrink-0 hidden md:flex flex-col">
            <div class="h-16 flex items-center justify-center border-b border-slate-800">
                <span class="text-xl font-bold tracking-wider text-teal-400">BioMedOps</span>
            </div>
            <nav class="flex-1 px-4 py-6 space-y-2">
                <a href="{{ route('assets.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('assets.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">
                    Asset Dashboard
                </a>
                <a href="{{ route('tickets.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('tickets.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">
                    Maintenance Tickets
                </a>
                <a href="{{ route('receiving.create') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('receiving.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">
                    Receive Equipment
                </a>
                <a href="{{ route('operators.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('operators.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">
                    Staffing & Roster
                </a>
                <a href="{{ route('corrective-actions.index') }}" class="block px-4 py-2.5 rounded-lg text-sm font-medium hover:bg-slate-800 {{ request()->routeIs('corrective-actions.*') ? 'bg-slate-800 text-teal-400' : 'text-slate-300' }}">
                    Corrective Actions
                </a>
            </nav>
            <div class="p-4 border-t border-slate-800 text-xs text-slate-500">
                <p>Logged in as Admin (ID: 1)</p>
            </div>
        </aside>

        <!-- Main Content Area -->
        <div class="flex-1 flex flex-col overflow-y-auto">
            <header class="h-16 bg-white border-b border-slate-200 flex items-center px-8 shadow-sm">
                <h1 class="text-xl font-semibold text-slate-800">@yield('header', 'Dashboard')</h1>
            </header>

            <main class="p-8">
                <!-- Flash Messages -->
                @if(session('success'))
                    <div class="mb-6 p-4 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded-lg flex items-center shadow-sm">
                        <svg class="w-5 h-5 mr-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path></svg>
                        {{ session('success') }}
                    </div>
                @endif
                @if(session('error'))
                    <div class="mb-6 p-4 bg-rose-50 border border-rose-200 text-rose-700 rounded-lg flex items-center shadow-sm">
                        <svg class="w-5 h-5 mr-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path></svg>
                        {{ session('error') }}
                    </div>
                @endif

                @yield('content')
            </main>
        </div>
    </div>
</body>
</html>