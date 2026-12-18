(() => {
  const form = document.getElementById('po-upload');
  const input = form.elements.document;
  const status = document.getElementById('po-progress');
  document.addEventListener('paste', event => {
    const file = event.clipboardData?.files[0];
    if (!file || !file.type.startsWith('image/')) return;
    const transfer = new DataTransfer();
    transfer.items.add(file);
    input.files = transfer.files;
    status.textContent = 'Screenshot ready to read.';
    event.preventDefault();
  });
  form.addEventListener('submit', () => {
    form.querySelector('button').disabled = true;
    status.textContent = 'Reading the document locally. Photos can take a few seconds.';
  });
  window.addEventListener('pageshow', () => {
    form.querySelector('button').disabled = false;
    status.textContent = '';
  });
})();
