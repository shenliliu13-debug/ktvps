(function () {
  "use strict";

  var internalGroup = /Debian\^/g;

  function cleanPreviewLabel(label) {
    var changed = false;
    var walker = document.createTreeWalker(label, NodeFilter.SHOW_TEXT);
    var node;

    while ((node = walker.nextNode())) {
      if (!node.nodeValue || node.nodeValue.indexOf("Debian^") === -1) {
        continue;
      }
      node.nodeValue = node.nodeValue.replace(internalGroup, "");
      changed = true;
    }

    if (label.title && label.title.indexOf("Debian^") !== -1) {
      label.title = label.title.replace(internalGroup, "");
      changed = true;
    }
    return changed;
  }

  function cleanAll() {
    document
      .querySelectorAll(".right-main .info .des .name")
      .forEach(cleanPreviewLabel);
  }

  var scheduled = false;
  function scheduleClean() {
    if (scheduled) {
      return;
    }
    scheduled = true;
    window.requestAnimationFrame(function () {
      scheduled = false;
      cleanAll();
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", scheduleClean, { once: true });
  } else {
    scheduleClean();
  }

  if (document.body) {
    new MutationObserver(scheduleClean).observe(document.body, {
      childList: true,
      subtree: true,
      characterData: true,
    });
  }
})();
