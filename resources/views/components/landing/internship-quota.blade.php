@php
    use App\Models\InternshipLocation;
@endphp

<section id="kuota-magang" aria-labelledby="quota-heading" class="scroll-mt-16 bg-background py-12 sm:py-16">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="flex flex-col gap-5 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <p class="flex items-center gap-2 text-sm font-semibold text-teal-700">
                    <i data-lucide="map-pin" class="h-4 w-4" aria-hidden="true"></i>
                    Lokasi penempatan
                </p>
                <h2 id="quota-heading" class="mt-2 text-2xl font-bold text-balance text-navy sm:text-3xl xl:text-4xl">Kuota Magang, KP, dan PKL</h2>
                @if ($openCount)
                    <p class="mt-3 text-slate-600">
                        <strong class="font-semibold text-navy">{{ $openCount }} dari {{ $locations->count() }} lokasi</strong> masih memiliki kuota.
                    </p>
                @elseif ($locations->isNotEmpty())
                    <p class="mt-3 text-slate-600">Belum ada lokasi yang tercatat memiliki sisa kuota.</p>
                @endif
            </div>

            @if ($locations->isNotEmpty())
                <div hidden data-quota-filters class="flex flex-col gap-3 sm:flex-row">
                    <label class="relative flex flex-1 items-center">
                        <span class="sr-only">Cari nama lokasi, bidang, atau kota</span>
                        <i data-lucide="search" class="pointer-events-none absolute left-4 h-5 w-5 text-slate-500" aria-hidden="true"></i>
                        <input type="search" data-quota-search placeholder="Cari lokasi, bidang, atau kota"
                            class="h-12 w-full min-w-0 rounded-xl border border-slate-300 bg-white pr-3 pl-11 text-navy placeholder:text-slate-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ocean lg:w-80">
                    </label>
                    <label class="relative flex items-center">
                        <span class="sr-only">Filter status kuota</span>
                        <select data-quota-status class="h-12 w-full cursor-pointer appearance-none rounded-xl border border-slate-300 bg-white pr-11 pl-4 text-navy focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ocean">
                            <option value="">Semua status</option>
                            @foreach (InternshipLocation::QUOTA_LABELS as $status => $label)
                                <option value="{{ $status }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <i data-lucide="chevron-down" class="pointer-events-none absolute right-4 h-4 w-4 text-ocean" aria-hidden="true"></i>
                    </label>
                </div>
            @endif
        </div>

        @if ($locations->isEmpty())
            <p class="mt-6 rounded-2xl border border-border bg-white p-6 text-slate-600">
                Dinas belum menerbitkan daftar lokasi magang. Silakan cek kembali nanti.
            </p>
        @else
            <div class="mt-6 overflow-hidden rounded-3xl border border-border bg-white shadow-sm">
                <table class="block w-full scroll-mt-20 text-left text-sm md:table">
                    <caption class="sr-only">Ketersediaan kuota magang per lokasi. Lokasi yang masih memiliki kuota ditampilkan lebih dulu.</caption>
                    <thead class="sr-only bg-secondary/60 text-ocean md:not-sr-only md:table-header-group">
                        <tr>
                            <th scope="col" class="px-6 py-4 font-semibold">Lokasi magang</th>
                            <th scope="col" class="w-52 px-4 py-4 font-semibold">Status kuota</th>
                            <th scope="col" class="w-40 px-6 py-4 text-right font-semibold">Sisa kuota</th>
                        </tr>
                    </thead>
                    <tbody class="block md:table-row-group">
                        @foreach ($locations as $location)
                            @php
                                $badge = match ($location->quota_status) {
                                    InternshipLocation::QUOTA_AVAILABLE => 'bg-emerald-50 text-emerald-800',
                                    InternshipLocation::QUOTA_LIMITED => 'bg-amber-50 text-amber-800',
                                    InternshipLocation::QUOTA_FULL, InternshipLocation::QUOTA_UNAVAILABLE => 'bg-rose-50 text-rose-800',
                                    default => 'bg-slate-100 text-slate-600',
                                };
                            @endphp
                            <tr data-location-status="{{ $location->quota_status }}"
                                class="grid grid-cols-[1fr_auto] items-center gap-3 border-t border-border p-4 first:border-0 md:table-row">
                                <th scope="row" class="col-span-2 text-left font-semibold md:px-6 md:py-4">
                                    <div class="flex items-center gap-3">
                                        <span class="hidden h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-secondary/70 text-ocean md:flex">
                                            <i data-lucide="building-2" class="h-4 w-4" aria-hidden="true"></i>
                                        </span>
                                        <div>
                                            <span data-location-name class="text-base leading-snug text-navy wrap-anywhere">{{ $location->name }}</span>
                                            @if ($location->quota_updated_at)
                                                <p class="mt-1 text-xs font-normal text-slate-600">
                                                    Diperbarui <time datetime="{{ $location->quota_updated_at->toDateString() }}">{{ $location->quota_updated_at->locale('id')->translatedFormat('j M Y') }}</time>
                                                </p>
                                            @endif
                                        </div>
                                    </div>
                                </th>
                                <td class="md:px-4 md:py-4">
                                    <span class="inline-flex items-center gap-2 rounded-full px-3 py-1.5 text-xs font-semibold {{ $badge }}">
                                        <span class="h-1.5 w-1.5 shrink-0 rounded-full bg-current"></span>
                                        {{ $location->quotaLabel() }}
                                    </span>
                                </td>
                                <td class="text-right font-semibold text-navy tabular-nums md:px-6 md:py-4">
                                    @if ($location->quota_available !== null)
                                        <span class="md:hidden">Sisa </span>{{ $location->quota_available }} orang
                                    @else
                                        <span class="hidden text-slate-500 md:inline" aria-hidden="true">—</span>
                                        <span class="sr-only">Jumlah belum tercantum</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <div hidden data-quota-empty class="px-4 py-8 text-center">
                    <p class="font-semibold text-navy">Tidak ada lokasi yang cocok.</p>
                    <button type="button" data-quota-reset class="mt-2 min-h-11 rounded-lg px-4 text-sm font-semibold text-ocean hover:bg-secondary">
                        Hapus pencarian dan filter
                    </button>
                </div>

                <div hidden data-quota-footer class="flex flex-wrap items-center justify-between gap-2 border-t border-border px-4 py-3 sm:px-6">
                    <p data-quota-count role="status" aria-atomic="true" class="text-sm text-slate-600 tabular-nums"></p>
                    <div data-quota-pages class="flex items-center gap-2">
                        @foreach (['prev' => 'sebelumnya', 'next' => 'berikutnya'] as $direction => $label)
                            <button type="button" data-quota-page="{{ $direction }}" aria-label="Halaman {{ $label }}"
                                class="flex h-11 w-11 items-center justify-center rounded-xl border border-ocean/25 text-ocean transition-colors enabled:hover:bg-secondary focus-visible:outline-2 focus-visible:outline-ocean disabled:cursor-default disabled:border-border disabled:text-slate-400">
                                <i data-lucide="{{ $direction === 'prev' ? 'chevron-left' : 'chevron-right' }}" class="h-5 w-5" aria-hidden="true"></i>
                            </button>
                        @endforeach
                    </div>
                </div>
            </div>

            <p class="mt-4 flex items-start gap-2 text-sm leading-relaxed text-slate-600">
                <i data-lucide="info" class="mt-0.5 h-4 w-4 shrink-0 text-ocean" aria-hidden="true"></i>
                Kuota dapat berubah. Dinas mengonfirmasi penerimaan melalui surat balasan.
            </p>
        @endif
    </div>
</section>
