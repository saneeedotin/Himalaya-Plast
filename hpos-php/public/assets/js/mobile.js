// Keep the original links, form controls and table headers in the document.
(() => {
  const mobile = matchMedia('(max-width: 760px)');
  const drawer = matchMedia('(max-width: 900px)');
  const compact = matchMedia('(max-width: 1100px)');
  const search = document.querySelector('.topsearch input');
  const placeholder = search?.placeholder;

  function prepareTable(table) {
    const head = table.tHead;
    if (!head || head.rows.length !== 1 || table.tBodies.length !== 1 ||
        (table.tFoot && Array.from(table.tFoot.rows).some(row => row.cells.length !== 2)) ||
        table.matches('.plan-board, .order-register') ||
        table.querySelector('table, [rowspan], thead [colspan], thead :is(button,input,select,a), tbody th')) return;

    const labels = Array.from(head.rows[0].cells, th => th.textContent.trim());
    if (labels.length < 3) return;
    const rows = Array.from(table.tBodies[0].rows);
    if (rows.length === 1 && rows[0].cells.length === 1 && rows[0].cells[0].colSpan === labels.length) {
      table.classList.add('empty-register');
      return;
    }
    if (!rows.length || table.querySelector('tbody [colspan]') ||
        rows.some(row => row.cells.length !== labels.length)) return;

    for (const row of rows) {
      for (const cell of row.cells) {
        const index = cell.cellIndex;
        const isAction = cell.matches('.actions, .row-tools') ||
          (index === labels.length - 1 && !labels[index]);
        if (isAction) cell.classList.add('record-actions');
        else if (labels[index]) cell.dataset.field = labels[index];
        if (!cell.textContent.trim() && !cell.children.length) cell.classList.add('record-blank');
      }
    }
    table.classList.add('records');
  }

  // Swipe for nearby filters or expand the full list without losing the current selection.
  const tabs = Array.from(document.querySelectorAll('main .tabs'));
  for (const [index, nav] of tabs.entries()) {
    if (nav.children.length < 4) continue;
    const group = document.createElement('div');
    group.className = 'filter-strip';
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'filter-toggle';
    nav.id ||= 'filters-' + index;
    button.setAttribute('aria-controls', nav.id);
    button.setAttribute('aria-expanded', 'false');
    button.setAttribute('aria-label', 'Show all filters');
    nav.before(group);
    group.append(nav, button);
    button.addEventListener('click', () => {
      const expanded = group.classList.toggle('expanded');
      button.setAttribute('aria-expanded', String(expanded));
      button.setAttribute('aria-label', expanded ? 'Collapse filters' : 'Show all filters');
      if (!expanded) centerSelection(nav);
    });
  }

  function centerSelection(nav) {
    const selected = nav.querySelector('[aria-current="page"], .active');
    if (selected) nav.scrollLeft = selected.offsetLeft - (nav.clientWidth - selected.offsetWidth) / 2;
  }

  function adapt() {
    if (search) search.placeholder = mobile.matches ? 'Search' : placeholder;
    if (compact.matches) document.querySelectorAll('main table.table:not(.records)').forEach(prepareTable);
    if (drawer.matches) tabs.forEach(centerSelection);
  }

  // Mobile keyboards can shrink just the visual viewport. Keep the focused
  // editor between the header and dock, without moving a zoomed page.
  const viewport = window.visualViewport;
  function keepEditorVisible() {
    const field = document.activeElement;
    if (!drawer.matches || !field.matches('main input, main textarea, main select') ||
        field.closest('dialog') || viewport.scale !== 1) return;
    const top = Math.max(viewport.offsetTop, document.querySelector('.topbar')?.getBoundingClientRect().bottom || 0);
    const bottom = Math.min(viewport.offsetTop + viewport.height,
      document.querySelector('.dock')?.getBoundingClientRect().top ?? Infinity);
    const box = field.getBoundingClientRect();
    if (bottom > top && (box.top < top || box.bottom > bottom)) {
      window.scrollBy(0, box.top - top - Math.max(8, (bottom - top - box.height) / 2));
    }
  }
  if (viewport) {
    viewport.addEventListener('resize', keepEditorVisible);
    document.addEventListener('focusin', () => requestAnimationFrame(keepEditorVisible));
  }

  adapt();
  mobile.addEventListener('change', adapt);
  compact.addEventListener('change', adapt);
  drawer.addEventListener('change', adapt);
  window.addEventListener('pageshow', event => { if (event.persisted) adapt(); });
})();
