// Each submit carries the server revision. Never retry an ambiguous save automatically.
(() => {
  const form = document.querySelector('[data-add-carton]');
  if (!form || !window.fetch) return;
  const find = selector => document.querySelector(selector);
  const count = find('[data-carton-count]');
  const boxed = find('[data-boxed]');
  const message = find('[data-carton-message]');
  const submit = form.querySelector('button');
  const refresh = find('[data-refresh-cartons]');
  const cap = Number(form.dataset.cap);
  const format = n => n.toLocaleString('en-IN', {maximumFractionDigits: 3});
  const {metres, weight, printed} = form.elements;
  let standard = Number(form.dataset.length);
  let kg = Number(form.dataset.kg);
  let busy = false;

  metres.addEventListener('input', () => {
    // Short cartons must have their own weight.
    if (Number(metres.value) !== standard && Number(weight.value) === kg) weight.value = '';
    else if (Number(metres.value) === standard && kg && !weight.value) weight.value = kg;
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    busy = true;
    const data = new FormData(form);
    const length = Number(data.get('metres'));
    const mass = Number(data.get('weight'));
    const code = String(data.get('printed')).trim();
    submit.disabled = true;
    message.textContent = 'Saving carton…';
    try {
      const response = await fetch(form.action, {
        method: 'POST', body: data, headers: { Accept: 'application/json' }, redirect: 'error'
      });
      const saved = await response.json();
      if (!response.ok && saved.error) {
        message.textContent = saved.error;
        refresh.hidden = false;
        return;
      }
      if (!response.ok || !saved.serial) throw new Error();
      const remaining = Number(saved.remaining);
      count.dataset.cartonCount = Number(count.dataset.cartonCount) + 1;
      count.dataset.weight = (Number(count.dataset.weight) + mass).toFixed(3);
      boxed.dataset.boxed = (Number(boxed.dataset.boxed) + length).toFixed(3);
      count.textContent = format(Number(count.dataset.cartonCount)) + ' · ' + format(Number(count.dataset.weight)) + ' kg';
      boxed.textContent = format(Number(boxed.dataset.boxed)) + ' m boxed';
      find('[data-unboxed]').textContent = format(remaining) + ' m';
      document.querySelectorAll('#cartons [name="revision"]').forEach(el => el.value = saved.revision);
      refresh.hidden = false;
      find('[data-carton-history]').hidden = true;
      message.textContent = saved.serial + (code ? ' · ' + code : '') + ' saved. ' +
        format(Number(count.dataset.cartonCount)) + ' cartons · ' + format(remaining) + ' m remaining.';
      if (remaining <= 0) {
        form.hidden = true;
        const warning = find('[data-unboxed-warning]');
        if (warning) warning.hidden = true;
        const hold = find('[data-retain]');
        if (hold) hold.hidden = true;
        return;
      }
      const store = find('[name="stored_m"]');
      if (store) store.value = store.max = String(remaining);
      if (!standard || standard > cap) { standard = length; kg = mass; }
      metres.max = Math.min(remaining, cap);
      metres.value = Math.min(remaining, standard);
      weight.value = remaining >= standard ? kg : '';
      const match = /^(.*?)([0-9]{1,12})$/.exec(code);
      const next = match && !/\d$/.test(match[1])
        ? match[1] + String(Number(match[2]) + 1).padStart(match[2].length, '0') : '';
      printed.value = next.length <= 60 ? next : '';
    } catch {
      message.textContent = 'Could not confirm the save. Reload the carton list before trying again.';
      refresh.hidden = false;
      form.hidden = true;
    } finally {
      busy = false;
      submit.disabled = form.hidden;
    }
  });
})();
