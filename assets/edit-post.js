// Toggle snippet/project fields based on the chosen post type.
document.addEventListener('DOMContentLoaded', () => {
  const select = document.querySelector('select[name="post_type"]');
  const snippetGroup = document.querySelector('[data-for-type="snippet"]');
  const projectGroup = document.querySelector('[data-for-type="project"]');
  const pollGroup = document.querySelector('[data-for-type="poll"]');
  const codeField = snippetGroup ? snippetGroup.querySelector('[name="code_content"]') : null;
  const contentField = document.querySelector('textarea[name="content"]');
  function update() {
    if (!select) return;
    const isSnippet = select.value === 'snippet';
    const isProject = select.value === 'project';
    const isPoll = select.value === 'poll';
    if (snippetGroup) snippetGroup.hidden = !isSnippet;
    if (projectGroup) projectGroup.hidden = !isProject;
    if (pollGroup) pollGroup.hidden = !isPoll;
    // A hidden required control makes the browser abort the submit with no
    // visible message ("An invalid form control ... is not focusable"), so only
    // require it while the field is actually shown.
    if (codeField) codeField.required = isSnippet;
    if (contentField) contentField.required = (select.value === 'discussion' || select.value === 'question' || select.value === 'project');
  }
  select?.addEventListener('change', update);
  update();
});
