@push('styles')
    <link rel="stylesheet" href="{{ asset('images/brand/footer-2c57a75.css') }}">
@endpush

<footer id="si-melayur-footer" class="border-t border-border bg-white">
    <div class="mx-auto max-w-7xl px-4 pt-14 pb-8 sm:px-6 lg:px-8">

        <div class="grid grid-cols-2 gap-x-6 gap-y-10 lg:grid-cols-[2fr_1fr_1fr] lg:gap-12">

            {{-- Logo instansi, deskripsi & mitra --}}
            <div class="col-span-2 lg:col-span-1">
                <div class="flex items-center gap-4" aria-label="Instansi pengelola">
                    <img src="{{ asset('images/brand/pemprov-jatim.png') }}" alt="Logo Pemerintah Provinsi Jawa Timur" width="127" height="180" loading="lazy" decoding="async" class="h-14 w-auto">
                    <img src="{{ asset('images/brand/dkp-jatim-wordmark.png') }}" alt="Logo Dinas Kelautan dan Perikanan Provinsi Jawa Timur" width="360" height="229" loading="lazy" decoding="async" class="h-10 w-auto">
                    <span class="h-10 w-px bg-border" aria-hidden="true"></span>
                    <div class="leading-tight">
                        <p class="text-[11px] font-medium uppercase tracking-wider text-muted-foreground">Pemerintah Provinsi Jawa Timur</p>
                        <p class="text-sm font-bold text-navy">Dinas Kelautan dan Perikanan</p>
                    </div>
                </div>

                <p class="mt-5 max-w-sm text-sm leading-relaxed text-muted-foreground">
                    Sistem Informasi Magang, Penelitian, dan Data Kelautan Jawa Timur berbasis dokumen resmi.
                </p>

                <img src="{{ asset('images/brand/telkom-university-surabaya.png') }}" alt="Logo Telkom University Surabaya" width="677" height="277" loading="lazy" decoding="async" class="mt-6 h-9 w-auto">
            </div>


            {{-- Navigation --}}
            <div>
                <h4 class="mb-4 text-sm font-semibold text-navy">Navigasi</h4>
                <ul class="space-y-2.5 text-sm text-muted-foreground">
                    <li><a href="#beranda" class="transition hover:text-ocean">Beranda</a></li>
                    <li><a href="#layanan" class="transition hover:text-ocean">Layanan</a></li>
                    <li><a href="#infografis" class="transition hover:text-ocean">Infografis</a></li>
                    <li><a href="#faq" class="transition hover:text-ocean">FAQ</a></li>
                </ul>
            </div>


            {{-- Access --}}
            <div>
                <h4 class="mb-4 text-sm font-semibold text-navy">Akses</h4>
                <ul class="space-y-2.5 text-sm text-muted-foreground">
                    <li><a href="{{ route('chatbot') }}" class="transition hover:text-ocean">Asisten SI-MELAYUR</a></li>
                    @auth('peserta')
                        <li><a href="{{ route('peserta.dashboard') }}" class="transition hover:text-ocean">Dashboard Peserta</a></li>
                    @else
                        <li><a href="{{ route('peserta.login') }}" class="transition hover:text-ocean">Masuk Peserta</a></li>
                        <li><a href="{{ route('peserta.register') }}" class="transition hover:text-ocean">Daftar Akun Peserta</a></li>
                    @endauth
                    <li><a href="#kontak-layanan" class="transition hover:text-ocean">Kontak Layanan</a></li>
                </ul>
            </div>

        </div>


        {{-- Footer Bottom --}}
        <div class="mt-12 flex flex-col items-center justify-between gap-3 border-t border-border pt-6 text-center sm:flex-row sm:text-left">
            <p class="text-xs text-muted-foreground">
                © {{ date('Y') }} Dinas Kelautan dan Perikanan Provinsi Jawa Timur. Hak cipta dilindungi.
            </p>

            <div class="flex flex-wrap items-center justify-center gap-x-5 gap-y-2 text-xs text-muted-foreground">
                <span>Kebijakan Privasi</span>
                <span>Disclaimer</span>
                <a href="{{ route('admin.login') }}" class="transition hover:text-ocean">Akses Administrator</a>
            </div>
        </div>
    </div>
</footer>
