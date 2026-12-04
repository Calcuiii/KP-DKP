<div data-chat-composer class="shrink-0 px-4 pb-4 pt-3 sm:px-6 sm:pb-6 {{ $chatAllowed ? '' : 'hidden' }}">
    <form data-chat-form class="mx-auto max-w-3xl">
        @csrf

        <div class="chatbot-composer-shell flex items-center gap-2 rounded-2xl px-4 py-4 transition focus-within:border-ocean/45 focus-within:ring-4 focus-within:ring-white/25">
            <textarea
                data-chat-input
                @disabled(! $chatAllowed)
                rows="1"
                maxlength="500"
                required
                placeholder="{{ $chatAllowed ? 'Tanyakan informasi tentang layanan DKP...' : 'Pilih layanan di atas untuk mulai bertanya...' }}"
                class="max-h-32 min-h-5 flex-1 resize-none bg-transparent text-sm leading-5 text-navy outline-none placeholder:text-muted-foreground"
            ></textarea>

            <div class="flex shrink-0 items-center gap-2">
                <span data-chat-character-count class="text-[10px] text-muted-foreground">0/500</span>

                <button
                    type="submit"
                    data-chat-send
                    disabled
                    class="flex h-9 w-9 items-center justify-center rounded-xl bg-ocean text-white transition hover:bg-navy disabled:cursor-not-allowed disabled:opacity-40"
                    aria-label="Kirim pertanyaan"
                >
                    <i data-lucide="send" class="h-4 w-4"></i>
                </button>
            </div>
        </div>

        <div class="mt-2 flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-lg bg-white/75 px-3 py-1 text-xs text-navy">
            <span>Ketik nomor menu atau tulis pertanyaan Anda.</span>
            <button type="button" data-chat-topic-reset class="font-semibold text-ocean hover:underline disabled:opacity-50">0 · Pilihan layanan</button>
        </div>

        <p class="mx-auto mt-2 w-fit rounded-lg bg-white/55 px-3 py-1 text-center text-[10px] leading-4 text-navy/70 backdrop-blur-sm">
            Asisten SI-MELAYUR dapat menghasilkan jawaban yang kurang tepat. Pastikan kembali informasi penting melalui layanan resmi.
        </p>
    </form>
</div>
