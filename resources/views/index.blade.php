<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>LogView - {{ $config['app_name'] ?? 'Laravel' }} </title>

    <script>
        // Apply theme before paint (no flash).
        (function () {
            var t = localStorage.getItem('lv-theme');
            if (t === 'dark' || (!t && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
    <script src="{{ route('logview.asset', 'tailwindcss-3.4.17.js') }}"></script>
    <script>tailwind.config = { darkMode: 'class' };</script>
    <script defer src="{{ route('logview.asset', 'alpinejs-3.14.8.min.js') }}"></script>
    <style>
        [x-cloak] { display: none !important; }
        .lv-scroll::-webkit-scrollbar { width: 8px; height: 8px; }
        .lv-scroll::-webkit-scrollbar-thumb { background: rgba(127,127,127,.35); border-radius: 4px; }
        .lv-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
    </style>
</head>
<body class="h-full bg-slate-50 text-slate-800 dark:bg-slate-950 dark:text-slate-200 antialiased">
<script>window.Logview = @json($config);</script>

<div x-data="logview()" x-init="init()" x-cloak class="flex h-screen overflow-hidden">

    {{-- ===================== Sidebar: files ===================== --}}
    <aside class="hidden md:flex w-72 shrink-0 flex-col border-r border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900"
           :class="{ '!flex fixed inset-y-0 left-0 z-40 shadow-xl': sidebarOpen }">
        <div class="flex items-center justify-between px-4 h-14 border-b border-slate-200 dark:border-slate-800">
            <div class="flex items-center gap-2 font-semibold">
                <span class="inline-block w-2.5 h-2.5 rounded-full bg-indigo-500"></span> LogView - {{ $config['app_name'] ?? 'Laravel' }}
            </div>
            <button class="md:hidden text-slate-500" @click="sidebarOpen = false">✕</button>
        </div>
        <div class="p-3">
            <input x-model="fileFilter" type="search" placeholder="Filter files…"
                   class="w-full rounded-md border border-slate-300 dark:border-slate-700 bg-transparent px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
            <div class="mt-2 flex items-center gap-1.5">
                <select x-model="fileSort" @change="saveFileSort()" title="Sort files"
                        class="flex-1 rounded-md border border-slate-300 dark:border-slate-700 bg-transparent px-2 py-1 text-xs">
                    <option value="modified" class="text-slate-900">Sort: Last modified</option>
                    <option value="name" class="text-slate-900">Sort: Name</option>
                    <option value="size" class="text-slate-900">Sort: Size</option>
                    <option value="entries" class="text-slate-900">Sort: Entries (est.)</option>
                </select>
                <button @click="fileSortDir = fileSortDir === 'asc' ? 'desc' : 'asc'; saveFileSort()"
                        class="rounded-md border border-slate-300 dark:border-slate-700 px-2 py-1 text-xs hover:bg-slate-100 dark:hover:bg-slate-800"
                        :title="fileSortDir === 'asc' ? 'Ascending' : 'Descending'" x-text="fileSortDir === 'asc' ? '↑ Asc' : '↓ Desc'"></button>
            </div>
        </div>
        <nav class="flex-1 overflow-y-auto lv-scroll px-2 pb-4 space-y-0.5">
            <template x-for="f in filteredFiles" :key="f.id">
                <button @click="selectFile(f.id)"
                        class="w-full text-left rounded-md px-3 py-2 text-sm transition"
                        :class="f.id === file ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300' : 'hover:bg-slate-100 dark:hover:bg-slate-800'">
                    <div class="truncate font-medium">
                        <span x-show="f.folder" class="text-slate-400" x-text="f.folder + '/'"></span><span x-text="f.name"></span>
                    </div>
                    <div class="mt-0.5 flex gap-2 text-xs text-slate-500">
                        <span x-text="f.size_human"></span>·
                        <span x-text="'~' + fmtNum(f.estimated_entries) + ' entries'"></span>
                    </div>
                    <div class="text-xs text-slate-400" x-text="relTime(f.modified_at)"></div>
                </button>
            </template>
            <p x-show="!files.length && !loadingFiles" class="px-3 py-6 text-sm text-slate-500">No log files found.</p>
        </nav>
    </aside>

    {{-- ===================== Main ===================== --}}
    <main class="flex-1 flex flex-col min-w-0">
        {{-- Toolbar --}}
        <header class="border-b border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900">
            <div class="flex flex-wrap items-center gap-2 px-4 py-2.5">
                <button class="md:hidden rounded-md border border-slate-300 dark:border-slate-700 px-2 py-1" @click="sidebarOpen = true">☰</button>
                <div class="min-w-0 mr-auto">
                    <div class="truncate font-semibold" x-text="currentFile ? currentFile.id : 'Select a file'"></div>
                    <div class="text-xs text-slate-500" x-show="currentFile">
                        <span x-text="currentFile?.size_human"></span> ·
                        modified <span x-text="relTime(currentFile?.modified_at)"></span>
                    </div>
                </div>

                <select x-model.number="tail" @change="setupTail()" title="Live tail"
                        class="rounded-md border border-slate-300 dark:border-slate-700 bg-transparent px-2 py-1.5 text-sm">
                    <option value="0" class="text-slate-900">Live: off</option>
                    <option value="5" class="text-slate-900">Live: 5s</option>
                    <option value="15" class="text-slate-900">Live: 15s</option>
                    <option value="30" class="text-slate-900">Live: 30s</option>
                </select>
                <span x-show="tail > 0" class="relative flex h-2.5 w-2.5" title="Live tail active">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-emerald-500"></span>
                </span>

                <button @click="toggleFilters()" class="btn md:hidden relative" title="Show / hide filters">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M3 4h18l-7 8v6l-4 2v-8L3 4z"/></svg>
                    <span class="ml-1" x-text="showFilters ? 'Hide' : 'Filters'"></span>
                    <span x-show="activeFilterCount" class="absolute -top-1.5 -right-1.5 min-w-[1.1rem] h-[1.1rem] px-1 rounded-full bg-indigo-600 text-white text-[10px] font-bold flex items-center justify-center"
                          x-text="activeFilterCount"></span>
                </button>
                <button @click="reload()" class="btn" title="Refresh">↻</button>
                <button @click="toggleWrap()" class="btn" x-text="wrap ? 'Wrap: on' : 'Wrap: off'"></button>
                <button @click="toggleTheme()" class="btn" x-text="dark ? '☀︎' : '☾'" title="Toggle theme"></button>

                <template x-if="currentFile">
                    <div class="flex gap-2">
                        <a x-show="cfg.allowDownload" :href="cfg.routes.download + '?file=' + encodeURIComponent(file)" class="btn">Download</a>
                        <button x-show="cfg.allowClear" @click="clearFile()" class="btn text-amber-600">Clear</button>
                        <button x-show="cfg.allowDelete" @click="deleteFile()" class="btn text-red-600">Delete</button>
                    </div>
                </template>
            </div>

            {{-- Filters: always visible on desktop, collapsible on mobile --}}
            <div :class="showFilters ? 'block' : 'hidden md:block'">
            <div class="flex flex-wrap items-center gap-2 px-4 pb-3">
                <input x-model="q" @input.debounce.400ms="reload()" type="search" placeholder="Search (server-side stream)…"
                       class="flex-1 min-w-[12rem] rounded-md border border-slate-300 dark:border-slate-700 bg-transparent px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500">
                <label class="flex items-center justify-between w-full sm:w-auto text-xs text-slate-500">From
                    <input x-model="from" @change="reload()" type="datetime-local" class="ml-1 flex-1 sm:flex-none rounded-md border border-slate-300 dark:border-slate-700 bg-transparent px-2 py-1 text-sm">
                </label>
                <label class="flex items-center justify-between w-full sm:w-auto text-xs text-slate-500">To
                    <input x-model="to" @change="reload()" type="datetime-local" class="ml-1 flex-1 sm:flex-none rounded-md border border-slate-300 dark:border-slate-700 bg-transparent px-2 py-1 text-sm">
                </label>
                <button x-show="q || from || to || levels.length" @click="resetFilters()" class="text-xs text-indigo-600 hover:underline">Reset</button>
            </div>
            <div class="flex flex-wrap items-center gap-1.5 px-4 pb-3">
                <template x-for="lvl in cfg.levels" :key="lvl">
                    <button @click="toggleLevel(lvl)"
                            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 transition"
                            :class="[levelClass(lvl), levels.length && !levels.includes(lvl) ? 'opacity-35' : '', levels.includes(lvl) ? 'ring-2 ring-offset-1 dark:ring-offset-slate-900' : '']">
                        <span x-text="lvl"></span>
                        <span class="rounded-full bg-black/10 dark:bg-white/10 px-1.5" x-text="fmtNum(stats.counts?.[lvl] ?? 0)"></span>
                    </button>
                </template>
                <span x-show="stats.size && !stats.complete" class="text-xs text-slate-500"
                      x-text="'counting… ' + Math.round(100 * stats.scanned / Math.max(1, stats.size)) + '%'"></span>
            </div>
            </div>
        </header>

        {{-- Entries list --}}
        <section class="flex-1 overflow-y-auto lv-scroll" x-ref="list">
            <div x-show="error" class="m-4 rounded-md bg-red-50 dark:bg-red-500/10 text-red-700 dark:text-red-300 px-4 py-3 text-sm" x-text="error"></div>

            <table class="w-full text-sm" x-show="entries.length">
                <thead class="sticky top-0 z-10 bg-slate-100/95 dark:bg-slate-900/95 backdrop-blur text-xs uppercase text-slate-500">
                <tr>
                    <th class="text-left px-4 py-2 w-28">Level</th>
                    <th class="text-left px-2 py-2 w-44 hidden sm:table-cell">Time</th>
                    <th class="text-left px-2 py-2 w-24 hidden lg:table-cell">Env</th>
                    <th class="text-left px-2 py-2">Message</th>
                </tr>
                </thead>
                <tbody>
                <template x-for="e in entries" :key="e.id">
                    <tr @click="open(e)" class="cursor-pointer border-b border-slate-100 dark:border-slate-800/70 hover:bg-indigo-50/60 dark:hover:bg-slate-800/60"
                        :class="{ 'bg-indigo-50 dark:bg-slate-800': selected && selected.id === e.id, 'animate-pulse': e._new }">
                        <td class="px-4 py-2 align-top">
                            <span class="inline-block rounded px-2 py-0.5 text-[11px] font-bold ring-1" :class="levelClass(e.level)" x-text="e.level"></span>
                        </td>
                        <td class="px-2 py-2 align-top whitespace-nowrap text-slate-500 lv-mono text-xs hidden sm:table-cell" x-text="e.date ?? '—'"></td>
                        <td class="px-2 py-2 align-top text-slate-500 text-xs hidden lg:table-cell" x-text="e.environment ?? ''"></td>
                        <td class="px-2 py-2 align-top w-full max-w-0">
                            <div class="lv-mono text-[13px]" :class="wrap ? 'whitespace-pre-wrap break-all line-clamp-3' : 'truncate'"
                                 x-text="e.message || (e.exception && e.exception.message) || '(empty)'"></div>
                            <div class="mt-1 flex flex-wrap gap-2 text-[11px] text-slate-500">
                                <span x-show="e.exception?.class" class="text-rose-500 lv-mono" x-text="e.exception?.class"></span>
                                <span x-show="e.stack_trace.length" x-text="e.stack_trace.length + ' frames (' + e.app_frames + ' app)'"></span>
                                <span x-show="e.context" class="text-sky-600">context</span>
                                <span x-show="e.message_json" class="text-emerald-600">json</span>
                                <span x-show="e.truncated" class="text-amber-600">truncated</span>
                            </div>
                        </td>
                    </tr>
                </template>
                </tbody>
            </table>

            <div class="p-6 text-center text-sm text-slate-500" x-show="!loading && !entries.length && file && !error">
                No entries match the current filters<span x-show="partial"> in the scanned range</span>.
            </div>

            <div class="p-4 flex justify-center gap-3 items-center" x-show="file">
                <span x-show="loading" class="text-sm text-slate-500">Loading…</span>
                <button x-show="!loading && hasMore" @click="loadMore()" class="btn">
                    <span x-text="partial ? 'Continue searching older entries' : 'Load older entries'"></span>
                </button>
                <span x-show="!loading && !hasMore && entries.length" class="text-xs text-slate-400">Beginning of file reached.</span>
            </div>
        </section>
    </main>

    {{-- ===================== Detail drawer ===================== --}}
    <div x-show="selected" x-transition.opacity class="fixed inset-0 z-40 bg-black/40" @click="selected = null"></div>
    <aside x-show="selected"
           x-transition:enter="transition transform duration-200" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
           x-transition:leave="transition transform duration-150" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
           @keydown.escape.window="selected = null"
           class="fixed inset-y-0 right-0 z-50 w-full max-w-4xl flex flex-col bg-white dark:bg-slate-900 shadow-2xl border-l border-slate-200 dark:border-slate-800">
        <template x-if="selected">
            <div class="flex flex-col h-full min-h-0">
                <div class="flex items-start gap-3 px-5 py-4 border-b border-slate-200 dark:border-slate-800">
                    <span class="mt-0.5 rounded px-2 py-0.5 text-xs font-bold ring-1" :class="levelClass(selected.level)" x-text="selected.level"></span>
                    <div class="min-w-0 flex-1">
                        <div class="text-xs text-slate-500 lv-mono">
                            <span x-text="selected.timestamp"></span> · <span x-text="selected.environment"></span>
                            · offset <span x-text="selected.offset"></span> · <span x-text="fmtBytes(selected.size)"></span>
                        </div>
                        <div x-show="selected.exception?.class" class="mt-1 text-sm text-rose-600 dark:text-rose-400 lv-mono break-all" x-text="selected.exception?.class + (selected.exception?.code && selected.exception.code !== '0' ? ' (code ' + selected.exception.code + ')' : '')"></div>
                    </div>
                    <button @click="copy(selected.raw, 'raw')" class="btn" x-text="copied === 'raw' ? 'Copied ✓' : 'Copy raw'"></button>
                    <button @click="toggleWrap()" class="btn" x-text="wrap ? 'Wrap' : 'Scroll'"></button>
                    <button @click="selected = null" class="btn">✕</button>
                </div>

                <div class="flex-1 overflow-y-auto lv-scroll p-5 space-y-5 text-sm">
                    {{-- Message --}}
                    <section>
                        <h3 class="section-title">Message</h3>
                        <div class="relative group">
                            <button type="button" class="copy-btn" @click.stop="copy(selected.message, 'msg')" :title="copied === 'msg' ? 'Copied' : 'Copy message'"><svg x-show="copied !== 'msg'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'msg'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            <pre class="code pr-10" :class="wrapCls" x-text="selected.message || '(empty)'"></pre>
                        </div>
                    </section>

                    <section x-show="selected.exception">
                        <h3 class="section-title">Exception</h3>
                        <div class="relative group">
                            <button type="button" class="copy-btn" @click.stop="copy(exceptionText(selected), 'exc')" :title="copied === 'exc' ? 'Copied' : 'Copy exception'"><svg x-show="copied !== 'exc'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'exc'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            <pre class="code pr-10 text-rose-700 dark:text-rose-300" :class="wrapCls" x-text="selected.exception?.message"></pre>
                        </div>
                        <div x-show="selected.exception?.file" class="mt-1 text-xs lv-mono text-slate-500 break-all"
                             x-text="'at ' + selected.exception?.file + ':' + selected.exception?.line"></div>
                    </section>

                    <section x-show="selected.message_json">
                        <h3 class="section-title">JSON in message</h3>
                        <div class="relative group">
                            <button type="button" class="copy-btn" @click.stop="copy(pretty(selected.message_json), 'mjson')" :title="copied === 'mjson' ? 'Copied' : 'Copy JSON'"><svg x-show="copied !== 'mjson'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'mjson'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            <pre class="code pr-10" :class="wrapCls" x-text="pretty(selected.message_json)"></pre>
                        </div>
                    </section>

                    <section x-show="selected.context && Object.keys(selected.context).length">
                        <h3 class="section-title">Context</h3>
                        <div class="relative group">
                            <button type="button" class="copy-btn" @click.stop="copy(pretty(selected.context), 'ctx')" :title="copied === 'ctx' ? 'Copied' : 'Copy context'"><svg x-show="copied !== 'ctx'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'ctx'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            <pre class="code pr-10" :class="wrapCls" x-text="pretty(selected.context)"></pre>
                        </div>
                    </section>

                    <section x-show="selected.extra">
                        <h3 class="section-title">Additional output</h3>
                        <div class="relative group">
                            <button type="button" class="copy-btn" @click.stop="copy(prettyMaybe(selected.extra), 'extra')" :title="copied === 'extra' ? 'Copied' : 'Copy output'"><svg x-show="copied !== 'extra'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'extra'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            <pre class="code pr-10" :class="wrapCls" x-text="prettyMaybe(selected.extra)"></pre>
                        </div>
                    </section>

                    {{-- Stack trace --}}
                    <section x-show="selected.stack_trace.length" x-data="{ openTrace: true }">
                        <div class="flex items-center justify-between">
                            <button @click="openTrace = !openTrace" class="section-title flex items-center gap-1">
                                <span x-text="openTrace ? '▾' : '▸'"></span> Stack trace
                                <span class="font-normal normal-case text-slate-400" x-text="'(' + selected.app_frames + ' app, ' + selected.vendor_frames + ' vendor)'"></span>
                            </button>
                            <div class="flex gap-3 text-xs">
                                <button class="text-indigo-600" @click="showVendor = !showVendor" x-text="showVendor ? 'Collapse vendor' : 'Expand vendor'"></button>
                                <button type="button" class="copy-btn copy-btn-inline" @click.stop="copy(traceText(selected), 'trace')" :title="copied === 'trace' ? 'Copied' : 'Copy stack trace'"><svg x-show="copied !== 'trace'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'trace'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            </div>
                        </div>
                        <div x-show="openTrace" class="mt-2 rounded-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                            <template x-for="(g, gi) in frameGroups(selected.stack_trace)" :key="gi">
                                <div>
                                    <template x-if="g.type === 'app'">
                                        <div class="px-3 py-1.5 border-b border-slate-100 dark:border-slate-800 bg-amber-50/60 dark:bg-amber-500/5 lv-mono text-xs" :class="wrapCls">
                                            <span class="text-slate-400" x-text="'#' + g.frame.index"></span>
                                            <span class="font-semibold text-amber-800 dark:text-amber-300" x-text="g.frame.file + ':' + g.frame.line"></span>
                                            <div class="pl-6 text-slate-600 dark:text-slate-400" x-text="g.frame.call"></div>
                                        </div>
                                    </template>
                                    <template x-if="g.type === 'vendor'">
                                        <div class="border-b border-slate-100 dark:border-slate-800">
                                            <button x-show="!showVendor && !expanded[gi]" @click="expanded[gi] = true"
                                                    class="w-full text-left px-3 py-1 text-xs text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800"
                                                    x-text="'⋯ ' + g.frames.length + ' vendor frame' + (g.frames.length > 1 ? 's' : '') + ' hidden'"></button>
                                            <div x-show="showVendor || expanded[gi]">
                                                <template x-for="fr in g.frames" :key="fr.index">
                                                    <div class="px-3 py-1 lv-mono text-xs text-slate-500" :class="wrapCls">
                                                        <span class="text-slate-400" x-text="'#' + fr.index"></span>
                                                        <span x-text="fr.file ? fr.file + ':' + fr.line : ''"></span>
                                                        <span class="pl-2" x-text="fr.call"></span>
                                                    </div>
                                                </template>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </section>

                    <section x-data="{ showRaw: false }">
                        <button @click="showRaw = !showRaw" class="section-title flex items-center gap-1">
                            <span x-text="showRaw ? '▾' : '▸'"></span> Raw entry
                        </button>
                        <div x-show="showRaw" class="relative group mt-2">
                            <button type="button" class="copy-btn" @click.stop="copy(selected.raw, 'rawblock')" :title="copied === 'rawblock' ? 'Copied' : 'Copy raw entry'"><svg x-show="copied !== 'rawblock'" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><svg x-show="copied === 'rawblock'" class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg></button>
                            <pre class="code pr-10" :class="wrapCls" x-text="selected.raw"></pre>
                        </div>
                    </section>
                </div>
            </div>
        </template>
    </aside>

    {{-- Toast --}}
    <div x-show="toast" x-transition class="fixed bottom-4 left-1/2 -translate-x-1/2 z-[60] rounded-md bg-slate-900 text-white dark:bg-white dark:text-slate-900 px-4 py-2 text-sm shadow-lg" x-text="toast"></div>
</div>

<style type="text/tailwindcss">
    .btn { @apply inline-flex items-center rounded-md border border-slate-300 dark:border-slate-700 px-2.5 py-1.5 text-sm hover:bg-slate-100 dark:hover:bg-slate-800 transition; }
    .copy-btn { @apply absolute top-2 right-2 z-10 inline-flex items-center justify-center rounded-md p-1.5 text-slate-400 bg-white/80 dark:bg-slate-900/80 border border-slate-200 dark:border-slate-700 opacity-60 group-hover:opacity-100 hover:text-indigo-600 dark:hover:text-indigo-400 transition; }
    .copy-btn.copy-btn-inline { position: static; padding: 0.25rem; opacity: 1; }
    .section-title { @apply text-xs font-semibold uppercase tracking-wide text-slate-500 mb-1.5; }
    .code { @apply font-mono text-[12.5px] leading-relaxed rounded-md bg-slate-50 dark:bg-slate-950 border border-slate-200 dark:border-slate-800 p-3 overflow-x-auto; }
</style>

<script>
function logview() {
    const cfg = window.Logview;
    const csrf = document.querySelector('meta[name=csrf-token]').content;

    const LEVEL_CLASSES = {
        EMERGENCY: 'bg-red-700 text-white ring-red-800',
        ALERT:     'bg-red-600 text-white ring-red-700',
        CRITICAL:  'bg-rose-600 text-white ring-rose-700',
        ERROR:     'bg-red-100 text-red-700 ring-red-300 dark:bg-red-500/15 dark:text-red-300 dark:ring-red-500/40',
        WARNING:   'bg-amber-100 text-amber-800 ring-amber-300 dark:bg-amber-500/15 dark:text-amber-300 dark:ring-amber-500/40',
        NOTICE:    'bg-sky-100 text-sky-700 ring-sky-300 dark:bg-sky-500/15 dark:text-sky-300 dark:ring-sky-500/40',
        INFO:      'bg-emerald-100 text-emerald-700 ring-emerald-300 dark:bg-emerald-500/15 dark:text-emerald-300 dark:ring-emerald-500/40',
        DEBUG:     'bg-slate-100 text-slate-600 ring-slate-300 dark:bg-slate-500/15 dark:text-slate-300 dark:ring-slate-500/40',
        UNKNOWN:   'bg-slate-100 text-slate-500 ring-slate-200 dark:bg-slate-800 dark:text-slate-400 dark:ring-slate-700',
    };

    return {
        cfg,
        files: [], loadingFiles: false, fileFilter: '', file: null,
        fileSort: localStorage.getItem('lv-file-sort') || 'modified',
        fileSortDir: localStorage.getItem('lv-file-sort-dir') || 'desc', sidebarOpen: false,
        showFilters: localStorage.getItem('lv-filters') === '1',
        entries: [], nextCursor: null, hasMore: false, partial: false, loading: false, error: null,
        q: '', from: '', to: '', levels: [],
        stats: { counts: {}, complete: true },
        selected: null, showVendor: false, expanded: {},
        wrap: localStorage.getItem('lv-wrap') !== '0',
        dark: document.documentElement.classList.contains('dark'),
        tail: Number(localStorage.getItem('lv-tail') || 0), tailTimer: null,
        copied: null, toast: null, requestId: 0,

        get filteredFiles() {
            const f = this.fileFilter.toLowerCase();
            const list = f ? this.files.filter(x => x.id.toLowerCase().includes(f)) : [...this.files];
            const key = {
                name: x => x.id.toLowerCase(),
                size: x => x.size,
                modified: x => new Date(x.modified_at).getTime(),
                entries: x => x.estimated_entries ?? 0,
            }[this.fileSort] || (x => x.id);
            const dir = this.fileSortDir === 'asc' ? 1 : -1;
            return list.sort((a, b) => {
                const ka = key(a), kb = key(b);
                if (typeof ka === 'string') return dir * ka.localeCompare(kb, undefined, { numeric: true });
                return dir * (ka - kb) || a.id.localeCompare(b.id);
            });
        },
        saveFileSort() {
            localStorage.setItem('lv-file-sort', this.fileSort);
            localStorage.setItem('lv-file-sort-dir', this.fileSortDir);
        },
        get activeFilterCount() { return (this.q ? 1 : 0) + (this.from ? 1 : 0) + (this.to ? 1 : 0) + this.levels.length; },
        toggleFilters() { this.showFilters = !this.showFilters; localStorage.setItem('lv-filters', this.showFilters ? '1' : '0'); },
        get currentFile() { return this.files.find(f => f.id === this.file) || null; },
        get wrapCls() { return this.wrap ? 'whitespace-pre-wrap break-words' : 'whitespace-pre overflow-x-auto'; },

        async init() {
            const params = new URLSearchParams(location.search);
            await this.loadFiles();
            const wanted = params.get('file');
            const first = this.files.find(f => f.id === wanted) || this.files[0];
            if (first) this.selectFile(first.id);
            this.setupTail();
            this.$watch('selected', () => { this.expanded = {}; });
        },

        async api(url, opts = {}) {
            const res = await fetch(url, {
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest', ...(opts.body ? { 'Content-Type': 'application/json' } : {}) },
                credentials: 'same-origin', ...opts,
            });
            if (!res.ok) {
                let msg = res.status + ' ' + res.statusText;
                try { const j = await res.json(); msg = j.message || msg; } catch (_) {}
                throw new Error(msg);
            }
            return res.json();
        },

        async loadFiles() {
            this.loadingFiles = true;
            try { this.files = (await this.api(cfg.routes.files)).data; }
            catch (e) { this.error = e.message; }
            finally { this.loadingFiles = false; }
        },

        selectFile(id) {
            this.file = id;
            this.sidebarOpen = false;
            this.selected = null;
            const u = new URL(location.href); u.searchParams.set('file', id); history.replaceState(null, '', u);
            this.reload();
            this.loadStats();
        },

        query(cursor) {
            const p = new URLSearchParams({ file: this.file, per_page: cfg.perPage });
            if (cursor !== null && cursor !== undefined) p.set('cursor', cursor);
            if (this.q) p.set('q', this.q);
            if (this.from) p.set('from', this.from);
            if (this.to) p.set('to', this.to);
            this.levels.forEach(l => p.append('levels[]', l));
            return cfg.routes.entries + '?' + p.toString();
        },

        async reload() {
            if (!this.file) return;
            const id = ++this.requestId;
            this.loading = true; this.error = null;
            try {
                const res = await this.api(this.query(null));
                if (id !== this.requestId) return; // stale response
                this.entries = res.data;
                this.applyMeta(res.meta);
                this.$refs.list.scrollTop = 0;
            } catch (e) { if (id === this.requestId) { this.error = e.message; this.entries = []; } }
            finally { if (id === this.requestId) this.loading = false; }
        },

        async loadMore() {
            if (!this.hasMore || this.loading) return;
            const id = ++this.requestId;
            this.loading = true;
            try {
                const res = await this.api(this.query(this.nextCursor));
                if (id !== this.requestId) return;
                const seen = new Set(this.entries.map(e => e.id));
                this.entries.push(...res.data.filter(e => !seen.has(e.id)));
                this.applyMeta(res.meta);
            } catch (e) { this.error = e.message; }
            finally { if (id === this.requestId) this.loading = false; }
        },

        applyMeta(meta) {
            this.nextCursor = meta.next_cursor;
            this.hasMore = meta.has_more;
            this.partial = meta.partial;
            const i = this.files.findIndex(f => f.id === meta.file.id);
            if (i >= 0) this.files[i] = { ...this.files[i], ...meta.file, estimated_entries: this.files[i].estimated_entries };
        },

        async loadStats() {
            if (!this.file) return;
            const file = this.file;
            try {
                const res = await this.api(cfg.routes.stats + '?file=' + encodeURIComponent(file));
                if (file !== this.file) return;
                this.stats = res.data;
                if (!res.data.complete) setTimeout(() => this.loadStats(), 300); // resume incremental count
            } catch (_) {}
        },

        // ---- Live tail: fetch newest page, prepend entries newer than what we have.
        setupTail() {
            localStorage.setItem('lv-tail', this.tail);
            clearInterval(this.tailTimer);
            if (this.tail > 0) this.tailTimer = setInterval(() => this.tick(), this.tail * 1000);
        },
        async tick() {
            if (!this.file || this.loading || document.hidden) return;
            try {
                const res = await this.api(this.query(null));
                const top = this.entries.length ? this.entries[0].offset : -1;
                const current = this.currentFile;
                if (current && res.meta.file.size < current.size) { // truncated/rotated
                    this.entries = res.data; this.applyMeta(res.meta); this.loadStats(); return;
                }
                const fresh = res.data.filter(e => e.offset > top).map(e => ({ ...e, _new: true }));
                if (fresh.length) {
                    this.entries.unshift(...fresh);
                    setTimeout(() => fresh.forEach(e => { const x = this.entries.find(y => y.id === e.id); if (x) x._new = false; }), 1500);
                    this.loadStats();
                }
                const i = this.files.findIndex(f => f.id === res.meta.file.id);
                if (i >= 0) this.files[i] = { ...this.files[i], ...res.meta.file, estimated_entries: this.files[i].estimated_entries };
            } catch (_) {}
        },

        toggleLevel(l) {
            this.levels = this.levels.includes(l) ? this.levels.filter(x => x !== l) : [...this.levels, l];
            this.reload();
        },
        resetFilters() { this.q = ''; this.from = ''; this.to = ''; this.levels = []; this.reload(); },

        open(e) { this.selected = e; },

        async clearFile() {
            if (!confirm('Truncate "' + this.file + '"? This cannot be undone.')) return;
            try {
                await this.api(cfg.routes.clear, { method: 'POST', body: JSON.stringify({ file: this.file }) });
                this.notify('File cleared'); await this.loadFiles(); this.reload(); this.loadStats();
            } catch (e) { this.notify(e.message); }
        },
        async deleteFile() {
            if (!confirm('Delete "' + this.file + '" permanently?')) return;
            try {
                await this.api(cfg.routes.destroy, { method: 'DELETE', body: JSON.stringify({ file: this.file }) });
                this.notify('File deleted'); this.file = null; this.entries = []; this.stats = { counts: {}, complete: true };
                await this.loadFiles(); if (this.files[0]) this.selectFile(this.files[0].id);
            } catch (e) { this.notify(e.message); }
        },

        frameGroups(frames) {
            const groups = [];
            for (const f of frames) {
                if (!f.vendor) { groups.push({ type: 'app', frame: f }); continue; }
                const last = groups[groups.length - 1];
                if (last && last.type === 'vendor') last.frames.push(f); else groups.push({ type: 'vendor', frames: [f] });
            }
            return groups;
        },
        exceptionText(e) {
            const x = e.exception || {};
            return [x.class ? x.class + (x.code && x.code !== '0' ? ' (code ' + x.code + ')' : '') : null, x.message, x.file ? 'at ' + x.file + ':' + x.line : null].filter(Boolean).join('\n');
        },
        traceText(e) { return e.stack_trace.map(f => '#' + f.index + ' ' + (f.file ? f.file + '(' + f.line + '): ' : '') + f.call).join('\n'); },

        pretty(v) { try { return JSON.stringify(v, null, 2); } catch (_) { return String(v); } },
        prettyMaybe(s) {
            const t = (s || '').trim();
            if ((t.startsWith('{') && t.endsWith('}')) || (t.startsWith('[') && t.endsWith(']'))) {
                try { return JSON.stringify(JSON.parse(t), null, 2); } catch (_) {}
            }
            return s;
        },

        async copy(text, key) {
            try { await navigator.clipboard.writeText(text); }
            catch (_) { // non-HTTPS fallback
                const ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
                document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove();
            }
            this.copied = key; setTimeout(() => { if (this.copied === key) this.copied = null; }, 1500);
        },

        toggleWrap() { this.wrap = !this.wrap; localStorage.setItem('lv-wrap', this.wrap ? '1' : '0'); },
        toggleTheme() {
            this.dark = !this.dark;
            document.documentElement.classList.toggle('dark', this.dark);
            localStorage.setItem('lv-theme', this.dark ? 'dark' : 'light');
        },
        notify(msg) { this.toast = msg; setTimeout(() => this.toast = null, 2500); },

        levelClass(l) { return LEVEL_CLASSES[l] || LEVEL_CLASSES.UNKNOWN; },
        fmtNum(n) { return n === null || n === undefined ? '?' : Number(n).toLocaleString(); },
        fmtBytes(b) { const u = ['B','KB','MB','GB']; let i = 0; while (b >= 1024 && i < 3) { b /= 1024; i++; } return (i ? b.toFixed(1) : b) + ' ' + u[i]; },
        relTime(iso) {
            if (!iso) return '';
            const s = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
            if (s < 60) return s + 's ago'; if (s < 3600) return Math.round(s / 60) + 'm ago';
            if (s < 86400) return Math.round(s / 3600) + 'h ago'; return new Date(iso).toLocaleString();
        },
    };
}
</script>
</body>
</html>
