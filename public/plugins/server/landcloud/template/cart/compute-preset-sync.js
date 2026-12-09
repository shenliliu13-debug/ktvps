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

  function configItem(title) {
    var items = document.querySelectorAll(".config-item");
    for (var index = 0; index < items.length; index += 1) {
      var caption = items[index].querySelector(".config-tit");
      if (caption && caption.textContent.trim() === title) {
        return items[index];
      }
    }
    return null;
  }

  function configInput(title) {
    var item = configItem(title);
    return item ? item.querySelector(".config-way input") : null;
  }

  function setInputValue(input, value) {
    if (input && input.value !== value) {
      input.value = value;
    }
  }

  function lockDisplayField(title) {
    var item = configItem(title);
    if (!item) {
      return;
    }
    var select = item.querySelector(".el-select");
    var input = item.querySelector(".config-way input");
    var suffix = item.querySelector(".el-input__suffix");
    if (select && select.style.pointerEvents !== "none") {
      select.style.pointerEvents = "none";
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
    var names = document.querySelectorAll(".right-main .info .des .name");
    for (var index = 0; index < names.length; index += 1) {
      var text = (names[index].textContent || "").trim();
      if (text.indexOf(label + "：") !== 0) {
        continue;
      }
      var next = label + "：" + value;
      if (text !== next) {
        names[index].textContent = next;
      }
      if (names[index].title !== next) {
        names[index].title = next;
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

  function sync() {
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

  document.addEventListener("pointerdown", rememberSelectedOption, true);
  document.addEventListener("mousedown", rememberSelectedOption, true);
  document.addEventListener("click", rememberSelectedOption, true);

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", scheduleSync, { once: true });
  } else {
    scheduleSync();
  }

  if (document.body) {
    new MutationObserver(scheduleSync).observe(document.body, {
      childList: true,
      subtree: true,
      characterData: true,
      attributes: true,
      attributeFilter: ["class"]
    });
  }
})();
