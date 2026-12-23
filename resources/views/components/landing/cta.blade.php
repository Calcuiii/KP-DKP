<section id="kontak-layanan" class="bg-white py-16">
    <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
        <div class="rounded-3xl bg-[#faf8f3] px-6 py-12 text-center ring-1 ring-inset ring-stone-200 sm:px-12">
            <h2 class="mb-3 text-3xl font-bold text-navy">
                Siap Memulai Layanan Anda di SI-MELAYUR?
            </h2>

            <p class="mx-auto mb-8 max-w-lg text-stone-600">
                Buat akun peserta untuk mempersiapkan pengajuan, atau gunakan Asisten SI-MELAYUR jika Anda masih membutuhkan informasi.
            </p>

            <div class="flex flex-wrap justify-center gap-3">
                <a href="{{ auth('peserta')->check() ? route('peserta.dashboard') : route('peserta.register') }}" class="inline-flex items-center gap-2 rounded-xl bg-[#0B6FB8] px-7 py-3.5 text-sm font-semibold text-white transition-colors hover:bg-[#095A96] focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#0B6FB8]">
                    <i data-lucide="file-check" class="h-4 w-4" aria-hidden="true"></i>
                    {{ auth('peserta')->check() ? 'Buka Dashboard Saya' : 'Daftar sebagai Peserta' }}
                </a>
                <a href="{{ route('chatbot') }}" class="inline-flex items-center gap-2 rounded-xl border border-[#0B6FB8] bg-white px-7 py-3.5 text-sm font-semibold text-navy transition-colors hover:bg-stone-100 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-navy">
                    <i data-lucide="message-square" class="h-4 w-4 text-[#0B6FB8]" aria-hidden="true"></i>
                    Tanya Asisten
                </a>
            </div>
        </div>
    </div>
</section>
