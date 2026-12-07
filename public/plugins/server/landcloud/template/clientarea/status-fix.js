(function () {
  "use strict";

  var bridge = document.getElementById("landcloud-native-status-bridge");
  if (!bridge) {
    return;
  }

  var expectedHostId = String(bridge.getAttribute("data-host-id") || "");
  var currentHostId = "";
  try {
    currentHostId = String(new URLSearchParams(window.location.search).get("id") || "");
  } catch (error) {
    return;
  }
  if (!expectedHostId || currentHostId !== expectedHostId) {
    return;
  }

  var failedClass = "Failed";
  var failedText = "开通失败";
  var staleClasses = ["Unpaid", "Pending", "Active", "Suspended", "Deleted"];
  var observedRoot = null;
  var observer = null;

  function findRoot() {
    return document.querySelector(
      ".common_product_detail .main-card-title, " +
      "#template2.product-detail-page .info-top"
    );
  }

  function findStatusTag(root) {
    if (!root) {
      return null;
    }
    return root.querySelector(".tag, .host-status");
  }

  function applyFailedStatus(root) {
    var tag = findStatusTag(root);
    if (!tag) {
      return;
    }

    var hasStaleClass = staleClasses.some(function (className) {
      return tag.classList.contains(className);
    });
    if (!hasStaleClass
        && tag.classList.contains(failedClass)
        && tag.getAttribute("data-landcloud-status") === "failed_confirmed"
        && (tag.textContent || "").trim() === failedText) {
      return;
    }

    staleClasses.forEach(function (className) {
      tag.classList.remove(className);
    });
    tag.classList.add(failedClass);
    tag.style.color = "#FFA800";
    tag.style.background = "#FFF4DE";
    tag.setAttribute("data-landcloud-status", "failed_confirmed");
    if ((tag.textContent || "").trim() !== failedText) {
      tag.textContent = failedText;
    }
  }

  function attach(root) {
    if (!root || root === observedRoot) {
      return Boolean(root);
    }
    if (observer) {
      observer.disconnect();
    }
    observedRoot = root;
    applyFailedStatus(root);
    observer = new MutationObserver(function () {
      applyFailedStatus(root);
    });
    observer.observe(root, {
      attributes: true,
      attributeFilter: ["class"],
      characterData: true,
      childList: true,
      subtree: true
    });
    return true;
  }

  var attempts = 0;
  var bootstrap = window.setInterval(function () {
    attempts += 1;
    if (attach(findRoot()) || attempts >= 300) {
      window.clearInterval(bootstrap);
    }
  }, 100);

  attach(findRoot());
  window.addEventListener("beforeunload", function () {
    window.clearInterval(bootstrap);
    if (observer) {
      observer.disconnect();
    }
  }, { once: true });
})();
