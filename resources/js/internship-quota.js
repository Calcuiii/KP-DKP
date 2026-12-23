const section = document.querySelector('#kuota-magang');

if (section?.querySelector('[data-quota-filters]')) {
    const table = section.querySelector('table');
    const search = section.querySelector('[data-quota-search]');
    const status = section.querySelector('[data-quota-status]');
    const previous = section.querySelector('[data-quota-page="prev"]');
    const next = section.querySelector('[data-quota-page="next"]');
    const rows = Array.from(section.querySelectorAll('[data-location-status]'), row => ({
        row,
        name: row.querySelector('[data-location-name]').textContent.toLowerCase(),
        status: row.dataset.locationStatus,
    }));
    const pageSize = 5;
    let page = 0;

    function render() {
        const words = search.value.trim().toLowerCase().split(/\s+/);
        const start = page * pageSize;
        let count = 0;

        for (const location of rows) {
            const matches = (!status.value || location.status === status.value)
                && words.every(word => location.name.includes(word));
            location.row.hidden = !matches || count < start || count >= start + pageSize;
            if (matches) count++;
        }

        const end = Math.min(start + pageSize, count);
        table.hidden = count === 0;
        section.querySelector('[data-quota-empty]').hidden = count !== 0;
        section.querySelector('[data-quota-count]').textContent = count > pageSize
            ? `${start + 1}–${end} dari ${count} lokasi`
            : `${count} lokasi`;
        section.querySelector('[data-quota-pages]').hidden = count <= pageSize;
        previous.disabled = page === 0;
        next.disabled = end === count;
    }

    function filter() {
        page = 0;
        render();
    }

    function changePage(offset) {
        page += offset;
        render();
        if (table.getBoundingClientRect().top < 80) {
            table.scrollIntoView({ block: 'start', behavior: 'instant' });
        }
    }

    search.addEventListener('input', filter);
    status.addEventListener('change', filter);
    previous.addEventListener('click', () => changePage(-1));
    next.addEventListener('click', () => changePage(1));
    section.querySelector('[data-quota-reset]').addEventListener('click', () => {
        search.value = '';
        status.value = '';
        filter();
        search.focus();
    });

    // Without JavaScript all locations stay readable in the server-rendered table.
    render();
    section.querySelector('[data-quota-filters]').hidden = false;
    section.querySelector('[data-quota-footer]').hidden = false;
}
