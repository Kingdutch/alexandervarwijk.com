/**
 * @file
 * Short/Long switch and Copy button of the Bio and photo component.
 *
 * Without JavaScript both bios show and the buttons stay hidden.
 */
((Drupal, once) => {
  Drupal.behaviors.avBio = {
    attach(context) {
      once('av-bio', '.av-bio__card', context).forEach((card) => {
        const controls = card.querySelector('.av-bio__controls');
        const status = card.querySelector('.av-bio__status');
        const show = (variant) => {
          card.querySelectorAll('[data-av-bio]').forEach((text) => {
            text.hidden = text.dataset.avBio !== variant;
          });
          card.querySelectorAll('[data-av-bio-show]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button.dataset.avBioShow === variant));
          });
        };
        controls.hidden = false;
        show('short');
        card.querySelectorAll('[data-av-bio-show]').forEach((button) => {
          button.addEventListener('click', () => show(button.dataset.avBioShow));
        });
        card.querySelector('[data-av-bio-copy]').addEventListener('click', async () => {
          const visible = card.querySelector('[data-av-bio]:not([hidden])');
          try {
            await navigator.clipboard.writeText(visible.innerText.trim());
            status.textContent = Drupal.t('Copied');
          }
          catch {
            status.textContent = Drupal.t('Select the text to copy it');
          }
        });
      });
    },
  };
})(Drupal, once);
