/**
 * @file
 * Delivery promise countdowns that stay right on cached pages.
 *
 * The server renders a sentence that is true whenever it is read ("Order by
 * 14:00 CET on Mon 30 Nov to ship the same day") and a data attribute with
 * the next deadlines. This script replaces the sentence with a countdown
 * ("Order within 2 hours 14 minutes to ship today") and moves on to the next
 * deadline when one passes, so HTML kept by any cache, however long, still
 * shows the promise for the moment it is read.
 *
 * Accessibility: the countdown is a role="timer" element, which screen
 * readers read when asked but do not announce as it changes, so the minute
 * ticks are silent. When a deadline passes and the promise itself changes,
 * the new promise is announced once through Drupal.announce(), a polite live
 * region; several promises changing at once are announced as one message.
 *
 * The visitor's clock is not trusted. The payload carries the server's time
 * when the page was built ("generated"); at attach, the script works out
 * how far the browser's clock is behind it and counts from the corrected
 * time from then on. Pages that are built for each request ("fresh": the
 * checkout review) give the server's exact time, so a clock that is slow or
 * fast is corrected both ways. A page that may have been cached only proves
 * a clock slow, never fast, because its "generated" is older than the page
 * is; when the clock is behind by more than a couple of minutes the script
 * leaves the server's sentence, which is true at any time, instead of
 * guessing.
 */
((Drupal, once) => {
  // Markers swapped in for placeholders so that translated sentences can be
  // split and filled with text nodes. Drupal.t() escapes only & " ' < >, so
  // these survive it, and no date label ever passes through HTML.
  const COUNTDOWN = '\u0001';
  const DATE = '\u0002';

  // How far behind a cached page's own time the browser's clock may be
  // before the script stops claiming anything relative: the clock is then
  // provably wrong, and by an unknown amount more than that.
  const CLOCK_TOLERANCE = 120000;

  const instances = new Set();
  const formatters = {};
  let timer = null;

  /**
   * Returns the calendar date of an instant in a time zone, as YYYY-MM-DD.
   *
   * @param {string} timezone
   *   An IANA time zone.
   * @param {number} milliseconds
   *   The instant.
   *
   * @return {string|null}
   *   The date, or null when the browser cannot convert time zones.
   */
  function dateIn(timezone, milliseconds) {
    try {
      if (!formatters[timezone]) {
        // Only the numeric parts are read, so the formatting locale does
        // not matter; Latin digits keep them parseable everywhere.
        formatters[timezone] = new Intl.DateTimeFormat('en-US', {
          timeZone: timezone,
          year: 'numeric',
          month: '2-digit',
          day: '2-digit',
          numberingSystem: 'latn',
        });
      }
      const parts = {};
      formatters[timezone]
        .formatToParts(new Date(milliseconds))
        .forEach((part) => {
          parts[part.type] = part.value;
        });
      return `${parts.year}-${parts.month}-${parts.day}`;
    } catch (e) {
      return null;
    }
  }

  /**
   * Returns the number of days from one YYYY-MM-DD date to another.
   *
   * @param {string} from
   *   The first date.
   * @param {string} to
   *   The second date.
   *
   * @return {number}
   *   The difference in days.
   */
  function daysBetween(from, to) {
    const [y1, m1, d1] = from.split('-').map(Number);
    const [y2, m2, d2] = to.split('-').map(Number);
    return Math.round(
      (Date.UTC(y2, m2 - 1, d2) - Date.UTC(y1, m1 - 1, d1)) / 86400000,
    );
  }

  /**
   * Formats a remaining time with its two largest units.
   *
   * @param {number} seconds
   *   Seconds remaining.
   *
   * @return {string}
   *   Such as "2 hours 14 minutes"; rounded up, so never "0 minutes".
   */
  function duration(seconds) {
    let minutes = Math.max(1, Math.ceil(seconds / 60));
    const days = Math.floor(minutes / 1440);
    minutes -= days * 1440;
    const hours = Math.floor(minutes / 60);
    minutes -= hours * 60;
    const units = [];
    if (days) {
      units.push(Drupal.formatPlural(days, '1 day', '@count days'));
    }
    if (hours) {
      units.push(Drupal.formatPlural(hours, '1 hour', '@count hours'));
    }
    if (minutes && !days) {
      units.push(Drupal.formatPlural(minutes, '1 minute', '@count minutes'));
    }
    if (units.length > 1) {
      return Drupal.t(
        '@larger @smaller',
        { '@larger': units[0], '@smaller': units[1] },
        { context: 'Delivery promise countdown' },
      );
    }
    return units[0];
  }

  /**
   * Fills a translated sentence's markers and puts it in an element.
   *
   * @param {HTMLElement} element
   *   The element to fill.
   * @param {string} template
   *   The sentence, with COUNTDOWN and DATE markers.
   * @param {object} values
   *   The countdown and date texts.
   *
   * @return {HTMLElement|null}
   *   The countdown element, or null when the sentence has none. It is kept
   *   and updated in place while the sentence stays the same, so a screen
   *   reader's cursor on it is not lost every minute.
   */
  function fill(element, template, values) {
    const fragment = document.createDocumentFragment();
    const pieces = [];
    let countdown = null;
    template.split(COUNTDOWN).forEach((part, i) => {
      if (i) {
        pieces.push(COUNTDOWN);
      }
      part.split(DATE).forEach((piece, j) => {
        if (j) {
          pieces.push(DATE);
        }
        pieces.push(piece);
      });
    });
    pieces.forEach((piece) => {
      if (piece === COUNTDOWN) {
        countdown = document.createElement('span');
        countdown.className = 'delivery-promise__countdown';
        countdown.setAttribute('role', 'timer');
        countdown.textContent = values.countdown;
        fragment.appendChild(countdown);
      } else if (piece === DATE) {
        fragment.appendChild(document.createTextNode(values.date));
      } else if (piece !== '') {
        fragment.appendChild(document.createTextNode(piece));
      }
    });
    element.replaceChildren(fragment);
    return countdown;
  }

  /**
   * Picks the sentence for the time left and the days until shipping.
   *
   * @param {boolean} counting
   *   Whether the countdown shows.
   * @param {number|null} days
   *   Days from today to the ship date, or null when unknown.
   *
   * @return {string}
   *   The translated sentence with markers.
   */
  function template(counting, days) {
    const args = { '@countdown': COUNTDOWN, '@date': DATE };
    if (counting) {
      if (days === 0) {
        return Drupal.t('Order within @countdown to ship today.', args);
      }
      if (days === 1) {
        return Drupal.t('Order within @countdown to ship tomorrow.', args);
      }
      return Drupal.t('Order within @countdown to ship on @date.', args);
    }
    if (days === 0) {
      return Drupal.t('Ships today.');
    }
    if (days === 1) {
      return Drupal.t('Ships tomorrow.');
    }
    return Drupal.t('Ships on @date.', args);
  }

  /**
   * Works out how far the browser's clock is behind the page's own time.
   *
   * @param {object} data
   *   The promise's payload.
   * @param {number} nowMs
   *   The browser's clock, in milliseconds.
   *
   * @return {number}
   *   Milliseconds to add to the browser's clock to get the server's time.
   *   Pages built for each request give it exactly, in both directions; a
   *   page that may be cached only shows a clock to be slow, because the
   *   time it was built is older than the page itself.
   */
  function clockOffset(data, nowMs) {
    const generated = (data.generated || 0) * 1000;
    return data.fresh ? generated - nowMs : Math.max(0, generated - nowMs);
  }

  /**
   * Returns whether a promise's instant can be worked out.
   *
   * @param {object} instance
   *   The element and its data.
   *
   * @return {boolean}
   *   False when the browser's clock is provably wrong by more than the
   *   tolerance on a page whose own time is only a lower bound.
   */
  function reliable(instance) {
    return instance.data.fresh || instance.offset <= CLOCK_TOLERANCE;
  }

  /**
   * Shows the promise for an instant.
   *
   * @param {object} instance
   *   The element and its data.
   * @param {number} at
   *   The instant, in seconds, on the server's clock.
   *
   * @return {boolean}
   *   Whether the promise changed since it was last shown, which is worth
   *   announcing; the first showing and countdown ticks are not.
   */
  function render(instance, at) {
    const { data, element } = instance;
    const index = data.segments.findIndex((segment) => segment[0] > at);
    if (index < 0) {
      // Every deadline the page knows has passed. Saying nothing is better
      // than a promise that may no longer hold.
      const changed = !element.hidden;
      element.hidden = true;
      instance.index = -1;
      return changed && instance.shown;
    }
    element.hidden = false;
    const [deadline, ship, arrivalIndex, backordered] = data.segments[index];
    const today = dateIn(data.tz, at * 1000);
    // "Today" and "tomorrow" are the store's. A visitor on another calendar
    // day would read them as their own, so they get the date instead.
    const visitorZone = Drupal.commerceDeliveryPromise.visitorTimezone();
    const visitorToday = visitorZone ? dateIn(visitorZone, at * 1000) : today;
    const days =
      today && visitorToday === today
        ? Math.max(0, daysBetween(today, ship))
        : null;
    const remaining = deadline - at;
    const counting = data.countdown > 0 && remaining <= data.countdown;
    const sentence = template(counting, days);
    const values = {
      countdown: counting ? duration(remaining) : '',
      date: (data.ship && data.ship[ship]) || ship,
    };

    const shipElement = element.querySelector('[data-delivery-promise-ship]');
    if (shipElement) {
      const key = `${sentence}|${values.date}`;
      if (key !== instance.key) {
        instance.countdown = fill(shipElement, sentence, values);
        instance.key = key;
        instance.text = values.countdown;
      } else if (instance.countdown && values.countdown !== instance.text) {
        // The same sentence with another number: update the element in
        // place rather than replacing it.
        instance.countdown.textContent = values.countdown;
        instance.text = values.countdown;
      }
    }
    const arrival =
      arrivalIndex >= 0 && data.arrival ? data.arrival[arrivalIndex] : '';
    const arrivalElement = element.querySelector(
      '[data-delivery-promise-arrival]',
    );
    if (arrivalElement) {
      if (arrivalElement.textContent !== arrival) {
        arrivalElement.textContent = arrival;
      }
      arrivalElement.hidden = arrival === '';
    }
    const backorderElement = element.querySelector(
      '[data-delivery-promise-backorder]',
    );
    if (backorderElement) {
      backorderElement.hidden = !backordered;
    }

    const changed = instance.shown && instance.index !== index;
    instance.index = index;
    instance.shown = true;
    return changed;
  }

  /**
   * Returns the text to announce for a promise that changed.
   *
   * @param {object} instance
   *   The element and its data.
   *
   * @return {string}
   *   The visible text of the promise.
   */
  function spoken(instance) {
    if (instance.element.hidden) {
      return Drupal.t('A delivery estimate on this page has expired.');
    }
    return Array.from(
      instance.element.querySelectorAll(
        '[data-delivery-promise-ship], [data-delivery-promise-arrival]:not([hidden])',
      ),
    )
      .map((element) => element.textContent.trim())
      .filter((text) => text !== '')
      .join(' ');
  }

  /**
   * Updates every promise on the page and schedules the next update.
   */
  function tick() {
    clearTimeout(timer);
    timer = null;
    const nowMs = Drupal.commerceDeliveryPromise.now();
    const changed = [];
    let wait = 60;
    let waiting = false;
    instances.forEach((instance) => {
      if (!instance.element.isConnected) {
        instances.delete(instance);
        return;
      }
      if (!reliable(instance)) {
        // The server's sentence stays: it is true whatever the time is.
        return;
      }
      const at = (nowMs + instance.offset) / 1000;
      if (render(instance, at)) {
        changed.push(instance);
      }
      if (instance.index >= 0) {
        // Wake up when the shown minute changes or the deadline passes.
        const remaining = instance.data.segments[instance.index][0] - at;
        wait = Math.min(wait, remaining % 60 || 60, remaining);
        waiting = true;
      }
    });
    if (changed.length === 1) {
      Drupal.announce(spoken(changed[0]));
    } else if (changed.length > 1) {
      Drupal.announce(
        Drupal.t('Delivery estimates on this page have been updated.'),
      );
    }
    // With every deadline passed there is nothing left to count down to;
    // returning to the tab or an AJAX insert starts it again.
    if (waiting) {
      timer = setTimeout(tick, Math.max(1, Math.ceil(wait)) * 1000);
    }
  }

  /**
   * The countdown's clock, which tests can replace.
   *
   * @namespace
   */
  Drupal.commerceDeliveryPromise = {
    /**
     * Returns the current time in milliseconds.
     *
     * @return {number}
     *   Milliseconds since the Unix epoch.
     */
    now() {
      return Date.now();
    },

    /**
     * Returns the visitor's time zone, which tests can replace.
     *
     * @return {string|null}
     *   An IANA time zone, or null when the browser cannot say.
     */
    visitorTimezone() {
      try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || null;
      } catch (e) {
        return null;
      }
    },

    /**
     * Updates every promise now, for example after changing the clock.
     */
    refresh() {
      tick();
    },

    /**
     * Measures the browser's clock against every page's time again.
     *
     * The measurement is made when a promise is attached; call this after
     * replacing now() (tests do) to make it again.
     */
    resync() {
      const nowMs = this.now();
      instances.forEach((instance) => {
        instance.offset = clockOffset(instance.data, nowMs);
      });
      tick();
    },
  };

  /**
   * Starts the countdown of every delivery promise added to the page.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Reads each promise's deadlines and shows the current one.
   * @prop {Drupal~behaviorDetach} detach
   *   Forgets promises removed from the page.
   */
  Drupal.behaviors.commerceDeliveryPromise = {
    attach(context) {
      // AJAX may hand over the promise element itself as the context.
      const selector = '[data-delivery-promise]';
      const elements =
        context.matches && context.matches(selector)
          ? [context]
          : context.querySelectorAll(selector);
      once('commerce-delivery-promise', elements).forEach((element) => {
        let data;
        try {
          data = JSON.parse(element.getAttribute('data-delivery-promise'));
        } catch (e) {
          return;
        }
        // An unknown format leaves the server's sentence, which is true.
        if (!data || data.v !== 1 || !Array.isArray(data.segments)) {
          return;
        }
        instances.add({
          element,
          data,
          index: -1,
          key: '',
          shown: false,
          countdown: null,
          text: '',
          offset: clockOffset(data, Drupal.commerceDeliveryPromise.now()),
        });
      });
      if (instances.size) {
        tick();
      }
    },
    detach(context, settings, trigger) {
      if (trigger !== 'unload') {
        return;
      }
      instances.forEach((instance) => {
        if (
          context === instance.element ||
          (context.contains && context.contains(instance.element))
        ) {
          instances.delete(instance);
        }
      });
    },
  };

  // Background tabs throttle timers; catch up as soon as the page is seen.
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && instances.size) {
      tick();
    }
  });
})(Drupal, once);
