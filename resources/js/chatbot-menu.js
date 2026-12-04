export const serviceMenus = {
    magang: {
        title: 'Magang / KP / PKL',
        items: [
            { label: 'Alur pendaftaran', question: 'Bagaimana alur pengajuan Magang / PKL?' },
            { label: 'Persyaratan dan template surat', question: 'Apa saja persyaratan pengajuan magang?' },
            { label: 'Ketentuan dan tata tertib', question: 'Bagaimana ketentuan peserta selama magang?' },
            { label: 'Laporan dan penyelesaian kegiatan', question: 'Bagaimana laporan dan penyelesaian kegiatan Magang / PKL?' },
            { label: 'Ketentuan sertifikat', question: 'Bagaimana penerbitan surat keterangan dan sertifikat?' },
        ],
    },
    wopps: {
        title: 'WOPPS',
        items: [
            { label: 'Persyaratan pengajuan', question: 'Apa saja persyaratan pengajuan penelitian atau permintaan data?' },
            { label: 'Pengajuan wawancara atau observasi', question: 'Bagaimana cara mengajukan wawancara atau observasi?' },
            { label: 'Dokumen yang perlu disiapkan', question: 'Dokumen apa saja yang perlu disiapkan untuk WOPPS?' },
            { label: 'Formulir dan kontak layanan', question: 'Ke mana saya mengirimkan dokumen pengajuan?' },
        ],
    },
};

// Navigation is handled locally; only complete questions reach the chat API.
export const resolveMenuCommand = (value, topic) => {
    const text = value.trim();
    if (text === '0') return { type: 'service', topic: null };
    if (!/^\d+$/.test(text)) return { type: 'question', question: text };
    if (!topic && (text === '1' || text === '2')) {
        return { type: 'service', topic: text === '1' ? 'magang' : 'wopps' };
    }
    const menu = serviceMenus[topic];
    const index = Number(text) - 1;
    if (menu && /^[1-9]$/.test(text) && menu.items[index]) {
        return { type: 'question', question: menu.items[index].question };
    }
    return { type: 'invalid', message: `Pilih nomor ${menu ? `1–${menu.items.length}` : '1 atau 2'}, ketik 0 untuk kembali ke pilihan layanan, atau tulis pertanyaan Anda.` };
};
