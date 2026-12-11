(function () {
  'use strict';
  let tableIndex = 0;

  function enhanceTables(root) {
  (root || document).querySelectorAll('table[data-admin-table-tools="true"]').forEach(function (table) {
    if (table.dataset.adminTableToolsReady === 'true') return;
    table.dataset.adminTableToolsReady = 'true';
    const index = tableIndex++;
    const tbody = table.tBodies[0];
    if (!tbody) return;
    const rows = Array.from(tbody.rows);
    if (!rows.length || rows.some(function (row) { return row.querySelector('td[colspan]'); })) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'd-flex flex-wrap gap-2 align-items-end justify-content-between my-3 admin-table-tools';
    const searchWrap = document.createElement('div');
    searchWrap.className = 'flex-grow-1';
    const searchLabel = document.createElement('label');
    searchLabel.className = 'form-label mb-1';
    searchLabel.htmlFor = 'adminTableSearch' + index;
    searchLabel.textContent = 'Search this table';
    const search = document.createElement('input');
    search.type = 'search';
    search.id = searchLabel.htmlFor;
    search.className = 'form-control form-control-sm';
    search.placeholder = 'Type to filter rows';
    searchWrap.append(searchLabel, search);

    const sizeWrap = document.createElement('div');
    sizeWrap.style.minWidth = '130px';
    const sizeLabel = document.createElement('label');
    sizeLabel.className = 'form-label mb-1';
    sizeLabel.htmlFor = 'adminTableSize' + index;
    sizeLabel.textContent = 'Rows per page';
    const size = document.createElement('select');
    size.id = sizeLabel.htmlFor;
    size.className = 'form-select form-select-sm';
    [10, 20, 50].forEach(function (count) {
      const option = document.createElement('option');
      option.value = String(count);
      option.textContent = String(count);
      size.appendChild(option);
    });
    size.value = '10';
    sizeWrap.append(sizeLabel, size);
    const summary = document.createElement('div');
    summary.className = 'small text-muted align-self-end pb-1';
    wrapper.append(searchWrap, sizeWrap, summary);
    table.parentNode.insertBefore(wrapper, table);

    const nav = document.createElement('nav');
    nav.className = 'mt-2';
    nav.setAttribute('aria-label', 'Table pages');
    const list = document.createElement('ul');
    list.className = 'pagination pagination-sm justify-content-center flex-wrap mb-0';
    nav.appendChild(list);
    table.parentNode.appendChild(nav);

    function render() {
      const query = search.value.trim().toLocaleLowerCase();
      const matches = rows.filter(function (row) {
        return !query || row.textContent.toLocaleLowerCase().includes(query);
      });
      const pageSize = Number(size.value);
      const pageCount = Math.max(1, Math.ceil(matches.length / pageSize));
      render.page = Math.min(render.page || 1, pageCount);
      const start = (render.page - 1) * pageSize;
      rows.forEach(function (row) { row.hidden = true; });
      matches.slice(start, start + pageSize).forEach(function (row) { row.hidden = false; });
      summary.textContent = matches.length ? 'Showing ' + (start + 1) + ' to ' + Math.min(start + pageSize, matches.length) + ' of ' + matches.length : 'No matching rows';
      list.replaceChildren();
      function addPage(label, page, disabled, active) {
        const item = document.createElement('li');
        item.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'page-link';
        button.textContent = label;
        button.disabled = disabled || active;
        button.addEventListener('click', function () { render.page = page; render(); });
        item.appendChild(button);
        list.appendChild(item);
      }
      addPage('Previous', Math.max(1, render.page - 1), render.page === 1, false);
      for (let page = 1; page <= pageCount; page += 1) {
        if (page === 1 || page === pageCount || Math.abs(page - render.page) <= 2) addPage(String(page), page, false, page === render.page);
      }
      addPage('Next', Math.min(pageCount, render.page + 1), render.page === pageCount, false);
    }
    search.addEventListener('input', function () { render.page = 1; render(); });
    size.addEventListener('change', function () { render.page = 1; render(); });
    render.page = 1;
    render();
  });
  }

  window.adminEnhanceTableTools = enhanceTables;
  enhanceTables(document);
}());
