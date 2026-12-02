/**
 * @file
 * Starts the countdown's clock long before any page the tests build.
 *
 * The tests stop the site's clock at the end of November 2026. A browser
 * clock behind a page's own time is provably wrong, so the countdown keeps
 * the server's sentence until a test sets the clock it wants. Left to the
 * real clock, which is behind those pages before that date and ahead of
 * them after it, the tests would pass or fail depending on the day they
 * run.
 */
((Drupal) => {
  const start = Date.now();
  // 1 January 2000, running on at the real rate.
  const base = Date.UTC(2000, 0, 1);
  Drupal.commerceDeliveryPromise.now = () => base + (Date.now() - start);
})(Drupal);
