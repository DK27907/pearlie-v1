<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rate your visit · {{ $hospital->name }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-50 text-slate-900">
    <main class="mx-auto max-w-xl space-y-6 px-4 py-10 sm:px-6">
        <header class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            <p class="text-sm font-semibold text-cyan-800">{{ $hospital->name }}</p>
            <h1 class="mt-2 text-2xl font-bold tracking-tight">How was your visit?</h1>
            <p class="mt-2 text-sm text-slate-600">Your feedback helps us improve our care.</p>
        </header>

        @if (session('status'))
            <p role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <p role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-900">{{ $errors->first() }}</p>
        @endif

        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">
            @if ($feedbackAlreadySubmitted)
                <p class="text-sm font-medium text-slate-700">Your rating has already been recorded. Thank you.</p>
            @else
                <form method="POST" action="{{ $submitUrl }}" class="space-y-6">
                    @csrf
                    <fieldset>
                        <legend class="text-sm font-semibold text-slate-900">Select a rating from 1 (Poor) to 5 (Excellent)</legend>
                        <div class="mt-4 grid grid-cols-5 gap-2">
                            @foreach ([1, 2, 3, 4, 5] as $score)
                                <label class="cursor-pointer">
                                    <input class="peer sr-only" type="radio" name="score" value="{{ $score }}" required>
                                    <span class="grid min-h-12 place-items-center rounded-xl border border-slate-300 bg-white font-semibold text-slate-800 peer-checked:border-cyan-800 peer-checked:bg-cyan-50 peer-checked:text-cyan-900 peer-focus-visible:outline peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-cyan-800">{{ $score }}</span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                    <button type="submit" class="w-full rounded-xl bg-[#0a2f44] px-4 py-3 text-sm font-semibold text-white hover:bg-cyan-900">Submit rating</button>
                </form>
            @endif
        </section>
    </main>
</body>
</html>
