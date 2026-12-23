/**
 * @file
 * Puts the bulk delete checkbox before the drag handle.
 *
 * Tabledrag adds its handle at the start of a row's first cell, which is the
 * bulk delete checkbox column. Move the handle to just after the checkbox so
 * the checkbox comes first.
 */

((Drupal, once) => {
  Drupal.behaviors.pbStringsBulkDelete = {
    attach(context) {
      once('pb-strings-bulk-delete', 'td.pb-strings-select', context).forEach(
        (cell) => {
          const handle = cell.querySelector('.tabledrag-handle');
          let checkbox = cell.querySelector('input[type="checkbox"]');
          if (!handle) {
            return;
          }
          // Climb to the checkbox's ancestor that sits next to the handle.
          while (checkbox && checkbox.parentElement !== handle.parentElement) {
            checkbox = checkbox.parentElement;
          }
          if (checkbox) {
            checkbox.after(handle);
          }
        },
      );
    },
  };
})(Drupal, once);
