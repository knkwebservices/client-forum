/**
 * forum.js
 * Some themes print the page title above the page. The forum's own heading
 * says the same, so this hides theirs.
 */
document.addEventListener('DOMContentLoaded', function () {
  'use strict';
  var own = document.querySelector('.clientforum h2');
  if (!own) return;
  Array.prototype.forEach.call(document.querySelectorAll('h1'), function (h1) {
    var text = h1.textContent.trim();
    if (text && document.title.trim().indexOf(text) === 0) {
      h1.style.display = 'none';
      own.setAttribute('role', 'heading');
      own.setAttribute('aria-level', '1');
    }
  });
});
