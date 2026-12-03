/**
 * @file
 * Prefills the Force Update form when the country or update type changes.
 *
 * Force App Update: fills Flag and the store fields with the selected
 * country's latest app update, or clears them if it has none.
 * Force Content Update: resets Flag, so it is always an explicit choice.
 * The values are provided in drupalSettings, so no request is needed.
 */

(($, Drupal, drupalSettings, once) => {
  Drupal.behaviors.pbForceUpdatePrefill = {
    attach(context) {
      once(
        'pb-force-update-prefill',
        'select[name="country_select"], select[name="update_type"]',
        context,
      ).forEach((element) => {
        $(element).on('change', () => {
          const $form = $(element.form);
          const country = $form.find(':input[name="country_select"]').val();
          const updateType = $form.find(':input[name="update_type"]').val();
          let values;
          if (updateType === 'content_update') {
            values = { flag: '' };
          } else if (updateType === 'app_update' && country) {
            values = (drupalSettings.pbForceUpdatePrefill || {})[country] || {
              flag: '',
              google_play_url: '',
              app_store_url: '',
              app_name: '',
            };
          } else {
            return;
          }
          Object.keys(values).forEach((name) => {
            $form
              .find(':input[name="' + name + '"]')
              .val(values[name])
              .trigger('change');
          });
        });
      });
    },
  };
})(jQuery, Drupal, drupalSettings, once);
