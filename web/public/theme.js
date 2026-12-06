// Shows the page in the theme of the last visit before the page loads, so that a dark page
// does not show light first (docs/interface.md). The keys and the values are those of
// src/lib/theme.ts: the choice of the last user, else the default of the brand of the domain.
// The browser can refuse to keep data: the page then follows the setting of the device until
// the panel loads.
(function () {
  function read(key) {
    try {
      return window.localStorage.getItem(key);
    } catch (e) {
      return null;
    }
  }
  var choice = read("cloudfactory.theme");
  if (choice !== "dark" && choice !== "light" && choice !== "system") choice = read("cloudfactory.brand-theme");
  var dark = choice === "dark";
  if (choice !== "dark" && choice !== "light") {
    try {
      dark = typeof window.matchMedia === "function" && window.matchMedia("(prefers-color-scheme: dark)").matches;
    } catch (e) {
      dark = false;
    }
  }
  document.documentElement.setAttribute("data-theme", dark ? "dark" : "light");
})();
