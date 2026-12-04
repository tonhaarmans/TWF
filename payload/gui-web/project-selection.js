// Reconcile the project list by ID, retaining buttons and keyboard focus.
function renderProjectList(box, s) {
  const existing = new Map();
  for (const b of Array.from(box.children)) {
    const id = b.dataset.projectId;
    if (!id || existing.has(id)) b.remove();
    else existing.set(id, b);
  }
  const seen = new Set();
  let index = 0;
  const selectedId = s.currentProjectId;
  const ordered = [...(s.projects || [])].sort((a,b) => (a.id===selectedId?-1:0)-(b.id===selectedId?-1:0) || String(a.name).localeCompare(String(b.name),undefined,{sensitivity:'base'}));
  const selectionChanged = box.dataset.activeProject !== selectedId;
  box.dataset.activeProject = selectedId || '';
  for (const p of ordered) {
    if (!p.id || seen.has(p.id)) continue;
    seen.add(p.id);
    let b = existing.get(p.id);
    if (!b) {
      b = document.createElement('button');
      b.dataset.projectId = p.id;
    }
    b.type = 'button';
    b.className = 'project-item' + (p.id === s.currentProjectId ? ' active' : '');
    if (b.textContent !== p.name) b.textContent = p.name;
    b.setAttribute('aria-current', p.id === s.currentProjectId ? 'true' : 'false');
    b.onclick = async () => {
      await api('/api.php?action=select', {method:'POST', body:JSON.stringify({projectId:p.id})});
      await refresh();
    };
    if (box.children[index] !== b) box.insertBefore(b, box.children[index] || null);
    index++;
  }
  for (const [id, b] of existing) if (!seen.has(id)) b.remove();
  if (selectionChanged) box.scrollTop = 0;
}
