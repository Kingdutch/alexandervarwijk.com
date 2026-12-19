/**
 * @file
 * Tells the server how long the contact form was open before it was sent.
 *
 * Measured in the browser, so the page with the form stays in the page cache
 * and the visitor's clock doesn't matter.
 */
((Drupal, once) => {
  Drupal.behaviors.avContact = {
    attach(context) {
      once('av-contact', 'form.av-contact-form', context).forEach((form) => {
        const shown = Date.now();
        form.addEventListener('submit', () => {
          form.elements.elapsed.value = String(
            Math.floor((Date.now() - shown) / 1000),
          );
        });
      });
    },
  };
})(Drupal, once);
