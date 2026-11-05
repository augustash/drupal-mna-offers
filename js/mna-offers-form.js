/**
 * @file
 * Keeps the offer form's status card honest as dates change, and adds quick
 * end-date choices.
 */
((Drupal, once, drupalSettings) => {
  const settings = () => drupalSettings.mnaOffers || {};

  const iso = (date) => {
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
  };

  const parse = (value) => {
    const [y, m, d] = value.split('-').map(Number);
    return new Date(y, m - 1, d);
  };

  const pretty = (value) => parse(value).toLocaleDateString(undefined, { month: 'long', day: 'numeric', year: 'numeric' });

  const daysBetween = (a, b) => Math.round((parse(b) - parse(a)) / 86400000);

  Drupal.behaviors.mnaOffersForm = {
    attach(context) {
      once('mna-offers-form', '.mna-of', context).forEach((form) => {
        const start = form.querySelector('input[name="start_date[0][value][date]"]');
        const end = form.querySelector('input[name="end_date[0][value][date]"]');
        const published = form.querySelector('input[name="status[value]"]');
        const card = form.querySelector('.mna-of-status');
        const presets = form.querySelector('.mna-of-presets');
        if (!card || !end) {
          return;
        }
        const label = card.querySelector('.mna-of-status__label');
        const detail = card.querySelector('.mna-of-status__detail');

        const update = () => {
          const today = settings().today;
          const s = start && start.value ? start.value : null;
          const e = end.value || null;
          let status = 'live';
          let text = '';
          if (published && !published.checked) {
            status = 'unpublished';
            text = Drupal.t('Not showing, whatever the dates say.');
          }
          else if (s && s > today) {
            status = 'scheduled';
            text = Drupal.t('Goes up on @date.', { '@date': pretty(s) });
          }
          else if (e && e < today) {
            status = 'expired';
            text = Drupal.t('Came down after @date.', { '@date': pretty(e) });
          }
          else if (e) {
            const left = daysBetween(today, e) + 1;
            text = Drupal.formatPlural(left, 'Today is its last day.', 'Until @date, @count days left.', { '@date': pretty(e) });
          }
          else {
            text = Drupal.t('No end date, so it stays up until you turn it off.');
          }
          const names = { live: Drupal.t('Showing now'), scheduled: Drupal.t('Coming up'), expired: Drupal.t('Ended'), unpublished: Drupal.t('Turned off') };
          card.dataset.status = status;
          label.textContent = names[status];
          detail.textContent = text;
        };

        [start, end, published].forEach((input) => input && input.addEventListener('input', update));
        [start, end, published].forEach((input) => input && input.addEventListener('change', update));

        if (presets) {
          presets.querySelectorAll('button[data-preset]').forEach((button) => {
            button.addEventListener('click', (event) => {
              event.preventDefault();
              const base = start && start.value && start.value > settings().today ? parse(start.value) : parse(settings().today);
              const preset = button.dataset.preset;
              if (preset === 'none') {
                end.value = '';
              }
              else if (preset === 'week2') {
                base.setDate(base.getDate() + 13);
                end.value = iso(base);
              }
              else if (preset === 'month') {
                end.value = iso(new Date(base.getFullYear(), base.getMonth() + 1, 0));
              }
              else if (preset === 'next-month') {
                end.value = iso(new Date(base.getFullYear(), base.getMonth() + 2, 0));
              }
              end.dispatchEvent(new Event('change', { bubbles: true }));
            });
          });
        }
        update();
      });
    },
  };

  // The preview shows the whole offer: the frame takes the height of what is
  // inside it, and follows it as images and web fonts arrive.
  Drupal.behaviors.mnaOffersPreview = {
    attach(context) {
      once('mna-offers-preview', '.mna-of__preview iframe', context).forEach((frame) => {
        // Measured from the offer rather than the document, which a theme's
        // min-height: 100vh would tie to the frame's own height.
        const content = () => frame.contentDocument && frame.contentDocument.querySelector('.mna-offers-preview-page');
        const fit = () => {
          const main = content();
          if (main) {
            frame.style.height = `${Math.ceil(main.getBoundingClientRect().bottom + frame.contentWindow.scrollY)}px`;
          }
        };
        const watch = () => {
          const main = content();
          if (!main) {
            return;
          }
          fit();
          if (frame.contentWindow.ResizeObserver) {
            new frame.contentWindow.ResizeObserver(fit).observe(main);
          }
        };
        frame.addEventListener('load', watch);
        // A frame that finished loading before this ran has no load event left.
        watch();
      });
    },
  };
})(Drupal, once, drupalSettings);
