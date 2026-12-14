(function () {
  "use strict";

  var host = document.getElementById("product-compute-presets");
  if (!host) {
    return;
  }

  var mappings;
  try {
    mappings = JSON.parse(host.getAttribute("data-mappings") || "[]");
  } catch (error) {
    return;
  }
  if (!Array.isArray(mappings) || !mappings.length) {
    return;
  }

  var byLabel = Object.create(null);
  mappings.forEach(function (mapping) {
    if (!mapping || typeof mapping.label !== "string") {
      return;
    }
    var cpu = String(mapping.cpu || "").trim();
    var memory = String(mapping.memory || "").trim();
    if (cpu && memory) {
      byLabel[mapping.label] = { cpu: cpu, memory: memory };
    }
  });

  var titles = Object.keys(byLabel);
  if (!titles.length) {
    return;
  }

  var pendingLabel = "";
  var lockedTitles = { CPU: true, "内存": true };
  var observedBodies = typeof WeakSet === "function" ? new WeakSet() : null;
  var listenedDocuments = typeof WeakSet === "function" ? new WeakSet() : null;
  var listenedFrames = typeof WeakSet === "function" ? new WeakSet() : null;

  function markSeen(set, value) {
    if (!set) {
      return false;
    }
    if (set.has(value)) {
      return true;
    }
    set.add(value);
    return false;
  }

  function accessibleDocuments() {
    var documents = [document];
    var queue = [document];
    while (queue.length) {
      var current = queue.shift();
      var frames = current.querySelectorAll("iframe");
      for (var index = 0; index < frames.length; index += 1) {
        var frame = frames[index];
        try {
          var child = frame.contentDocument;
          if (!child) {
            continue;
          }
          if (documents.indexOf(child) === -1) {
            documents.push(child);
            queue.push(child);
          }
          if (!markSeen(listenedFrames, frame)) {
            frame.addEventListener("load", scheduleSync);
          }
        } catch (error) {
          // Cross-origin frames are outside this cart adapter.
        }
      }
    }
    return documents;
  }

  function configItem(title) {
    var documents = accessibleDocuments();
    for (var docIndex = 0; docIndex < documents.length; docIndex += 1) {
      var items = documents[docIndex].querySelectorAll(".config-item");
      for (var index = 0; index < items.length; index += 1) {
        var caption = items[index].querySelector(".config-tit");
        if (caption && caption.textContent.trim() === title) {
          return items[index];
        }
      }
    }
    return null;
  }

  function configInput(title) {
    var item = configItem(title);
    return item ? item.querySelector(".config-way input") : null;
  }

  function setInputValue(input, value) {
    if (!input) {
      return;
    }
    if (input.value !== value) {
      input.value = value;
    }
    if (input.title !== value) {
      input.title = value;
    }
  }

  function lockDisplayField(title) {
    var item = configItem(title);
    if (!item) {
      return;
    }
    var select = item.querySelector(".el-select");
    var configWay = item.querySelector(".config-way");
    var input = item.querySelector(".config-way input");
    var suffix = item.querySelector(".el-input__suffix");
    if (select) {
      select.setAttribute("data-kt-compute-locked", "1");
      if (select.style.pointerEvents !== "none") {
        select.style.pointerEvents = "none";
      }
    }
    if (configWay && configWay.style.pointerEvents !== "none") {
      configWay.style.pointerEvents = "none";
    }
    if (input) {
      if (!input.readOnly) {
        input.readOnly = true;
      }
      if (input.tabIndex !== -1) {
        input.tabIndex = -1;
      }
      if (input.getAttribute("aria-readonly") !== "true") {
        input.setAttribute("aria-readonly", "true");
      }
      if (input.getAttribute("aria-disabled") !== "true") {
        input.setAttribute("aria-disabled", "true");
      }
      if (input.style.cursor !== "default") {
        input.style.cursor = "default";
      }
      if (input.style.color !== "rgb(96, 98, 102)") {
        input.style.color = "#606266";
      }
      if (input.style.background !== "rgb(245, 247, 250)") {
        input.style.background = "#f5f7fa";
      }
    }
    if (suffix && suffix.style.visibility !== "hidden") {
      suffix.style.visibility = "hidden";
    }
  }

  function setPreviewValue(label, value) {
    var documents = accessibleDocuments();
    for (var docIndex = 0; docIndex < documents.length; docIndex += 1) {
      var names = documents[docIndex].querySelectorAll(".right-main .info .des .name");
      for (var index = 0; index < names.length; index += 1) {
        var text = (names[index].textContent || "").trim();
        var prefix = text.indexOf(label + "：") === 0
          ? label + "："
          : (text.indexOf(label + ":") === 0 ? label + ":" : "");
        if (!prefix) {
          continue;
        }
        var next = prefix + value;
        if (text !== next) {
          names[index].textContent = next;
        }
        if (names[index].title !== next) {
          names[index].title = next;
        }
      }
    }
  }

  var scheduled = false;
  function scheduleSync() {
    if (scheduled) {
      return;
    }
    scheduled = true;
    window.requestAnimationFrame(function () {
      scheduled = false;
      sync();
    });
  }

  function observeDocument(doc) {
    if (!doc || !doc.body || markSeen(observedBodies, doc.body)) {
      return;
    }
    new MutationObserver(scheduleSync).observe(doc.body, {
      childList: true,
      subtree: true,
      characterData: true,
      attributes: true,
      attributeFilter: ["class"]
    });
  }

  function sync() {
    var documents = accessibleDocuments();
    for (var docIndex = 0; docIndex < documents.length; docIndex += 1) {
      observeDocument(documents[docIndex]);
      listenDocument(documents[docIndex]);
    }

    var presetInput = configInput("购买配置");
    if (!presetInput) {
      return;
    }
    var currentLabel = String(presetInput.value || "").trim();
    var selected = byLabel[currentLabel];
    if (pendingLabel) {
      selected = byLabel[pendingLabel] || selected;
      if (currentLabel === pendingLabel) {
        pendingLabel = "";
      }
    }
    selected = selected || byLabel[titles[0]];
    if (!selected) {
      return;
    }

    lockDisplayField("CPU");
    lockDisplayField("内存");
    setInputValue(configInput("CPU"), selected.cpu);
    setInputValue(configInput("内存"), selected.memory);
    setPreviewValue("CPU", selected.cpu);
    setPreviewValue("内存", selected.memory);
  }

  function configTitleFromEvent(event) {
    var target = event.target;
    var item = target && target.closest ? target.closest(".config-item") : null;
    var caption = item ? item.querySelector(".config-tit") : null;
    return caption ? caption.textContent.trim() : "";
  }

  function guardLockedField(event) {
    var title = configTitleFromEvent(event);
    if (!lockedTitles[title]) {
      return;
    }
    event.preventDefault();
    event.stopPropagation();
    if (event.stopImmediatePropagation) {
      event.stopImmediatePropagation();
    }
    scheduleSync();
  }

  function rememberSelectedOption(event) {
    var option = event.target && event.target.closest
      ? event.target.closest(".el-select-dropdown__item")
      : null;
    if (!option) {
      return;
    }
    var label = (option.textContent || "").trim();
    if (!byLabel[label]) {
      return;
    }
    pendingLabel = label;
    scheduleSync();
    window.setTimeout(scheduleSync, 0);
    window.setTimeout(scheduleSync, 80);
    window.setTimeout(scheduleSync, 180);
    window.setTimeout(scheduleSync, 400);
    window.setTimeout(scheduleSync, 700);
  }

  function listenDocument(doc) {
    if (!doc || markSeen(listenedDocuments, doc)) {
      return;
    }
    doc.addEventListener("pointerdown", rememberSelectedOption, true);
    doc.addEventListener("mousedown", rememberSelectedOption, true);
    doc.addEventListener("click", rememberSelectedOption, true);
    doc.addEventListener("pointerdown", guardLockedField, true);
    doc.addEventListener("mousedown", guardLockedField, true);
    doc.addEventListener("click", guardLockedField, true);
    doc.addEventListener("keydown", guardLockedField, true);
  }

  window.addEventListener("load", scheduleSync);
  window.addEventListener("pageshow", scheduleSync);

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", scheduleSync, { once: true });
  } else {
    scheduleSync();
  }

  if (document.body) {
    observeDocument(document);
  }
})();
