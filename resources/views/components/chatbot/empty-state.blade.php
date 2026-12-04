<section
    data-chat-empty
    class="flex min-h-0 flex-1 overflow-y-auto px-4 py-8 sm:px-6 sm:py-12"
>
    <div class="chatbot-pattern-content m-auto w-full max-w-2xl text-center">
        <div data-chat-welcome>
        <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-ocean text-white shadow-md shadow-ocean/15">
            <i data-lucide="fish" class="h-8 w-8"></i>
        </div>

        <h1 class="mt-5 text-2xl font-bold leading-tight text-navy sm:text-4xl">
            Halo, selamat datang di Asisten SI-MELAYUR!
        </h1>

        <p class="mx-auto mt-3 max-w-xl text-sm leading-6 text-muted-foreground sm:text-base">
            Saya siap membantu berdasarkan dokumen resmi Dinas Kelautan dan Perikanan Provinsi Jawa Timur. Anda ingin menanyakan informasi tentang apa?
        </p>
        </div>

        <div data-chat-topic-options class="mx-auto mt-8 grid max-w-2xl gap-3 text-left sm:grid-cols-2">
            <button
                type="button"
                data-chat-topic="magang"
                class="group flex min-h-28 items-center gap-4 rounded-2xl border border-ocean/20 bg-white px-5 py-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:border-ocean hover:shadow-md"
            >
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-ocean/10 text-ocean">
                    <i data-lucide="graduation-cap" class="h-5 w-5"></i>
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block text-base font-bold text-navy">1. Magang / KP / PKL</span>
                    <span class="mt-1 block text-xs leading-5 text-muted-foreground">Pengajuan, persyaratan, pelaksanaan, laporan, dan sertifikat.</span>
                </span>
                <i data-lucide="arrow-right" class="h-4 w-4 shrink-0 text-muted-foreground transition group-hover:translate-x-1 group-hover:text-ocean"></i>
            </button>

            <button
                type="button"
                data-chat-topic="wopps"
                class="group flex min-h-28 items-center gap-4 rounded-2xl border border-teal/20 bg-white px-5 py-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:border-teal hover:shadow-md"
            >
                <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-teal/10 text-teal">
                    <i data-lucide="search-check" class="h-5 w-5"></i>
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block text-base font-bold text-navy">2. WOPPS</span>
                    <span class="mt-1 block text-xs leading-5 text-muted-foreground">Wawancara, observasi, penelitian, permintaan data, dan layanan terkait.</span>
                </span>
                <i data-lucide="arrow-right" class="h-4 w-4 shrink-0 text-muted-foreground transition group-hover:translate-x-1 group-hover:text-teal"></i>
            </button>
        </div>

        <div data-chat-topic-panel class="mx-auto mt-7 hidden max-w-xl rounded-2xl border border-border bg-white/95 p-4 text-left shadow-sm">
            <h2 data-chat-menu-title class="px-3 text-base font-bold text-navy"></h2>
            <p class="mb-3 mt-1 px-3 text-xs leading-5 text-muted-foreground">Klik pilihan atau ketik nomornya. Anda juga boleh bertanya bebas.</p>
            <div data-chat-menu-items class="space-y-1"></div>
            <button type="button" data-chat-topic-reset class="mt-3 w-full border-t border-border px-3 pt-3 text-left text-sm font-semibold text-ocean disabled:opacity-50">0. Kembali ke pilihan layanan</button>
        </div>

        <div data-chat-intro-help class="mx-auto mt-7 flex max-w-xl items-start gap-3 rounded-2xl border border-white/80 bg-white/90 p-4 text-left shadow-sm">
            <i data-lucide="info" class="mt-0.5 h-5 w-5 shrink-0 text-ocean"></i>
            <p class="text-xs leading-5 text-muted-foreground sm:text-sm">
                Pilih layanan untuk melihat menu informasi. Ketik 0 kapan saja untuk kembali ke pilihan layanan.
            </p>
        </div>
    </div>
</section>
