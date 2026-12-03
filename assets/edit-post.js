// Toggle snippet/project fields based on the chosen post type.
document.addEventListener('DOMContentLoaded', () => {
  const select = document.querySelector('select[name="post_type"]');
  const snippetGroup = document.querySelector('[data-for-type="snippet"]');
  const projectGroup = document.querySelector('[data-for-type="project"]');
  const codeField = snippetGroup ? snippetGroup.querySelector('[name="code_content"]') : null;
  function update() {
    if (!select) return;
    const isSnippet = select.value === 'snippet';
    const isProject = select.value === 'project';
    if (snippetGroup) snippetGroup.hidden = !isSnippet;
    if (projectGroup) projectGroup.hidden = !isProject;
    // A hidden required control makes the browser abort the submit with no
    // visible message ("An invalid form control ... is not focusable"), so only
    // require it while the field is actually shown.
    if (codeField) codeField.required = isSnippet;
  }
  select?.addEventListener('change', update);
  update();
});
