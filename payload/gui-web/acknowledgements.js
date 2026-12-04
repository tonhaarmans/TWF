(() => {
  const link = document.getElementById('acknowledgementsLink');
  const dialog = document.getElementById('acknowledgementsDialog');
  const content = document.getElementById('acknowledgementsText');
  const close = document.getElementById('acknowledgementsClose');
  if (!link || !dialog || !content || !close) return;
  link.addEventListener('click', async event => {
    event.preventDefault();
    if (dialog.open) return;
    content.textContent = 'Loading acknowledgements…';
    dialog.showModal();
    try {
      const response = await fetch('acknowledgements.php', {cache: 'no-store'});
      if (!response.ok) throw new Error('Could not load acknowledgements.');
      content.textContent = await response.text();
    } catch (error) {
      content.textContent = 'Acknowledgements could not be loaded. Close this window and try again.';
    }
  });
  close.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', event => {
    const bounds = dialog.getBoundingClientRect();
    if (event.target === dialog && (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom)) dialog.close();
  });
  dialog.addEventListener('close', () => link.focus());
})();
