export default {
  extends: 'stylelint-config-standard',
  rules: {
    // Class names come from Drupal core and its BEM-style templates.
    'selector-class-pattern': null,
    // The visually hidden pattern follows Drupal core's; clip-path would change the built CSS.
    'property-no-deprecated': [true, { ignoreProperties: ['clip'] }],
  },
};
