export function formatArticleContent(root: Element) {
  root.querySelectorAll('pre').forEach((pre) => {
    const code = pre.querySelector('code');
    if (!code) return;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'copy-code';
    button.textContent = 'Copy';
    button.addEventListener('click', async () => {
      await navigator.clipboard.writeText(code.textContent || '');
      button.textContent = 'Copied';
      window.setTimeout(() => { button.textContent = 'Copy'; }, 1400);
    });
    pre.append(button);
  });

  root.querySelectorAll('img').forEach((image) => {
    if (!(image instanceof HTMLImageElement) || !image.alt || image.closest('figure')) return;
    const figure = document.createElement('figure');
    image.parentNode?.insertBefore(figure, image);
    figure.append(image);
    const caption = document.createElement('figcaption');
    caption.textContent = image.alt;
    figure.append(caption);
  });
}
