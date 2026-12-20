/**
 * @file
 * Person and length switches and Copy button of the Bio and photo component.
 *
 * Without JavaScript the default snippet shows and the controls stay hidden.
 */
((Drupal, once) => {
  Drupal.behaviors.avBio = {
    attach(context) {
      once('av-bio', '.av-bio__card', context).forEach((card) => {
        const status = card.querySelector('.av-bio__status');
        const texts = [...card.querySelectorAll('[data-av-bio]')];
        const lengthSwitch = card.querySelector('[data-av-bio-length]')?.parentElement;
        let [person, length] = texts[0].dataset.avBio.split('-');

        const has = (p, l) => texts.some((text) => text.dataset.avBio === `${p}-${l}`);
        const press = (attribute, value) => {
          card.querySelectorAll(`[${attribute}]`).forEach((button) => {
            button.setAttribute('aria-pressed', String(button.getAttribute(attribute) === value));
          });
        };
        const show = () => {
          // A person without the chosen length shows the length it has.
          if (!has(person, length)) {
            length = length === 'long' ? 'short' : 'long';
          }
          texts.forEach((text) => {
            text.hidden = text.dataset.avBio !== `${person}-${length}`;
          });
          press('data-av-bio-person', person);
          press('data-av-bio-length', length);
          if (lengthSwitch) {
            lengthSwitch.hidden = !(has(person, 'short') && has(person, 'long'));
          }
          status.textContent = '';
        };

        card.querySelectorAll('[data-av-bio-person], [data-av-bio-length]').forEach((button) => {
          button.addEventListener('click', () => {
            person = button.dataset.avBioPerson ?? person;
            length = button.dataset.avBioLength ?? length;
            show();
          });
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

        card.querySelectorAll('.av-bio__controls, .av-bio__copy').forEach((element) => {
          element.hidden = false;
        });
        show();
      });
    },
  };
})(Drupal, once);
