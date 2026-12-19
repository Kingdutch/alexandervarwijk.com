/**
 * @file
 * The main navigation's "Menu" button on narrow screens.
 *
 * Without this script the button stays hidden and the menu is a plain list.
 * The stylesheet hides the list behind the button only under 760px.
 */
((Drupal, once) => {
  Drupal.behaviors.avNavigation = {
    attach(context) {
      once('av-navigation', '.nav-toggle', context).forEach((button) => {
        const nav = button.closest('nav');
        const menu = nav.querySelector('.menu');
        const setOpen = (open) => button.setAttribute('aria-expanded', String(open));

        menu.id ||= `${nav.id}-list`;
        button.setAttribute('aria-controls', menu.id);
        button.hidden = false;
        nav.classList.add('has-toggle');

        button.addEventListener('click', () => {
          setOpen(button.getAttribute('aria-expanded') !== 'true');
        });
        nav.addEventListener('keydown', (event) => {
          if (event.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') {
            setOpen(false);
            button.focus();
          }
        });
      });
    },
  };
})(Drupal, once);
