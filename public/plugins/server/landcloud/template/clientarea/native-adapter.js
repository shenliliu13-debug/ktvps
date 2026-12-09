(function () {
  "use strict";

  function hostId(params) {
    return Number(params && params.id ? params.id : 0);
  }

  function endpoint(suffix) {
    return function (params) {
      return Axios.get(`/landcloud/${hostId(params)}${suffix}`, { params });
    };
  }

  function currentHostId() {
    try {
      return Number(new URLSearchParams(window.location.search).get("id") || 0);
    } catch (error) {
      return 0;
    }
  }

  function uiMessage(type, message) {
    const api = window.Vue && window.Vue.prototype;
    if (api && api[`$${type}`]) {
      api[`$${type}`](message);
      return;
    }
    window.alert(message);
  }

  window.cloudDetail = endpoint("");
  window.cloudStatus = endpoint("/status");
  window.remoteInfo = endpoint("/remote_info");
  window.ipList = endpoint("/ip");
  window.chartList = endpoint("/chart");
  window.getFlow = endpoint("/flow");
  window.getLog = endpoint("/log");
  window.renewStatus = function (params) {
    return Axios.get(`/landcloud/${hostId(params)}/renew/auto`, { params })
      .then(function (response) {
        const body = response && response.data ? response.data : {};
        if (body.status === 200 && body.data) {
          cancellationStateKnown = body.data.known !== false;
          cancellationEnabled = Number(body.data.cancel_at_period_end) === 1;
          renderCancellationButton();
        }
        return response;
      });
  };

  function upgradeInput(params) {
    const input = {};
    if (params && typeof params.optional_memory === "object" && params.optional_memory) {
      input.optional_memory = { ...params.optional_memory };
    }
    if (params && typeof params.toString === "function") {
      const optionalMemory = {};
      const query = String(params.toString());
      query.split("&").forEach(function (pair) {
        const parts = pair.split("=");
        let key = parts[0] || "";
        let value = parts[1] || "";
        try {
          key = decodeURIComponent(key.replace(/\+/g, " "));
          value = decodeURIComponent(value.replace(/\+/g, " "));
        } catch (error) {
          return;
        }
        const match = /^optional_memory\[(\d+)\]$/.exec(key);
        if (match) {
          optionalMemory[match[1]] = Number(value);
        }
      });
      if (Object.keys(optionalMemory).length > 0) {
        input.optional_memory = optionalMemory;
      }
    }
    return input;
  }

  function rejectNativeFailure(error) {
    const response = error && error.response && error.response.data;
    if (response && response.status !== 200) {
      return Promise.reject({ data: response });
    }
    return Promise.reject({
      data: {
        status: 400,
        msg: (response && response.msg) || (error && error.message) || "升级操作未完成，请稍后重试",
      },
    });
  }

  function adaptEmptyUpgradePromo() {
    const applyPromoCode = window.applyPromoCode;
    if (typeof applyPromoCode !== "function" || applyPromoCode.__landcloudWrapped) {
      return;
    }
    const wrapped = function (params) {
      if (!params || String(params.promo_code || "").trim() === "") {
        return Promise.resolve({
          data: {
            status: 200,
            msg: "ok",
            data: {
              discount: 0,
              exclude_with_client_level: 0,
            },
          },
        });
      }
      return applyPromoCode(params);
    };
    wrapped.__landcloudWrapped = true;
    window.applyPromoCode = wrapped;
  }

  function adaptNativeUpgradeDisplay() {
    const dialog = document.querySelector(".upgrade-dialog");
    if (!dialog) {
      return;
    }
    const formLabels = dialog.querySelectorAll(".el-form-item__label");
    let formItem = null;
    for (let index = 0; index < formLabels.length; index += 1) {
      const text = (formLabels[index].textContent || "").trim();
      if (text === "添加内存" || text === "升级配置") {
        formItem = formLabels[index].closest(".el-form-item");
        if (text === "添加内存") {
          formLabels[index].textContent = "升级配置";
        }
        break;
      }
    }
    if (!formItem) {
      return;
    }
    formItem.classList.add("landcloud-compute-upgrade");
    for (let index = 0; index < formLabels.length; index += 1) {
      if ((formLabels[index].textContent || "").trim() !== "防御") {
        continue;
      }
      const defenseItem = formLabels[index].closest(".el-form-item");
      if (defenseItem) {
        defenseItem.classList.add("landcloud-hide-upgrade-option");
      }
    }
  }

  let upgradeDisplayScheduled = false;
  function scheduleUpgradeDisplay() {
    if (upgradeDisplayScheduled) {
      return;
    }
    upgradeDisplayScheduled = true;
    window.requestAnimationFrame(function () {
      upgradeDisplayScheduled = false;
      adaptNativeUpgradeDisplay();
    });
  }

  let lastUpgradeQuote = null;
  let pendingUpgradeQuote = null;

  function cachedUpgradeQuote(key) {
    if (!lastUpgradeQuote || lastUpgradeQuote.key !== key) {
      return null;
    }
    if (Date.now() - lastUpgradeQuote.at > 5000) {
      lastUpgradeQuote = null;
      return null;
    }
    return lastUpgradeQuote.response;
  }

  window.upgradePackagePrice = function (id, params) {
    adaptEmptyUpgradePromo();
    const input = upgradeInput(params);
    if (!input.optional_memory) {
      return Promise.reject({ data: { status: 400, msg: "请选择要升级的配置" } });
    }
    const key = JSON.stringify(input);
    const cached = cachedUpgradeQuote(key);
    if (cached) {
      return Promise.resolve(cached);
    }
    if (pendingUpgradeQuote && pendingUpgradeQuote.key === key) {
      return pendingUpgradeQuote.promise;
    }
    let request;
    request = Axios.post(`/landcloud/${Number(id)}/upgrade/quote`, input)
      .then(function (response) {
        const body = response && response.data ? response.data : {};
        if (body.status !== 200 || !body.data) {
          return Promise.reject({ data: body });
        }
        const nativeResponse = {
          data: {
            status: 200,
            msg: body.msg || "ok",
            data: {
              price: Number(body.data.price),
              discount: 0,
              price_difference_client_level_discount: 0,
            },
          },
        };
        lastUpgradeQuote = {
          key,
          at: Date.now(),
          response: nativeResponse,
        };
        return nativeResponse;
      })
      .catch(function (error) {
        const response = error && error.response && error.response.data;
        const duplicate = response && response.status === 400
          && response.msg === "重复请求";
        if (duplicate) {
          const recent = cachedUpgradeQuote(key);
          if (recent) {
            return recent;
          }
        }
        return rejectNativeFailure(error);
      })
      .finally(function () {
        if (pendingUpgradeQuote && pendingUpgradeQuote.promise === request) {
          pendingUpgradeQuote = null;
        }
      });
    pendingUpgradeQuote = { key, promise: request };
    return request;
  };

  window.upgradeOrder = function (params) {
    const input = upgradeInput(params);
    if (!input.optional_memory) {
      return Promise.reject({ data: { status: 400, msg: "请选择要升级的配置" } });
    }
    return Axios.post(`/landcloud/${Number(params && params.id)}/upgrade/order`, input)
      .then(function (response) {
        const body = response && response.data ? response.data : {};
        if (body.status !== 200) {
          return Promise.reject({ data: body });
        }
        return response;
      })
      .catch(rejectNativeFailure);
  };

  window.image = function (params) {
    return Axios.get(`/product/${Number(params.id)}/landcloud/image`, { params });
  };

  window.checkImage = function (params) {
    return Axios.get(`/landcloud/${hostId(params)}/image/check`, { params });
  };

  window.powerOn = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/on`, params);
  };

  window.powerOff = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/off`, params);
  };

  window.reboot = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/reboot`, params);
  };

  window.hardReboot = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/reboot`, params);
  };

  window.hardOff = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/off`, params);
  };

  window.vncUrl = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/vnc`, params);
  };

  window.resetPassword = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/reset_password`, params);
  };

  window.reinstall = function (params) {
    return Axios.post(`/landcloud/${hostId(params)}/reinstall`, {
      ...params,
      confirm_data_loss: 1,
    });
  };

  window.rennewAuto = function (params) {
    return Axios.put(`/landcloud/${hostId(params)}/renew/auto`, params);
  };

  function refreshNativeCredentials() {
    if (typeof clientOperateVue === "undefined" || !clientOperateVue
      || typeof clientOperateVue.getRemoteInfo !== "function") {
      return;
    }
    clientOperateVue.getRemoteInfo();
  }

  let cancellationEnabled = false;
  let cancellationStateKnown = false;
  const cancellationSelector = ".row2-right .refund-btn, .r-t-r .refund-btn";

  function cancellationButton() {
    return document.querySelector(cancellationSelector);
  }

  function renderCancellationButton() {
    const button = cancellationButton();
    if (!button) {
      return;
    }
    const label = cancellationEnabled ? "恢复续订" : "到期退订";
    const title = cancellationEnabled
      ? "当前将在到期后停止续订，点击可恢复"
      : "当前到期后会继续续订，点击可设置到期停止";
    if (button.textContent !== label) {
      button.textContent = label;
    }
    if (button.getAttribute("title") !== title) {
      button.setAttribute("title", title);
    }
  }

  function toggleCancellation(button) {
    if (button.getAttribute("data-landcloud-pending") === "1") {
      return;
    }
    if (!cancellationStateKnown) {
      uiMessage("message", "暂时无法读取到期续订状态，请稍后刷新页面重试");
      return;
    }
    const nextEnabled = !cancellationEnabled;
    const message = nextEnabled
      ? "确认在当期到期后停止续订？"
      : "确认恢复到期续订？";
    const confirmApi = window.Vue && window.Vue.prototype && window.Vue.prototype.$confirm;
    const ask = confirmApi
      ? confirmApi.call(window.Vue.prototype, message, "提示", {
          confirmButtonText: "确认",
          cancelButtonText: "取消",
          type: "warning",
        })
      : Promise.resolve(window.confirm(message) ? "confirm" : "cancel");

    ask.then(function () {
      button.setAttribute("data-landcloud-pending", "1");
      button.style.pointerEvents = "none";
      return Axios.put(`/landcloud/${currentHostId()}/cancellation`, {
        enabled: nextEnabled ? 1 : 0,
      });
    }).then(function (response) {
      const body = response && response.data ? response.data : {};
      if (body.status !== 200) {
        throw new Error(body.msg || "到期续订设置失败");
      }
      cancellationEnabled = nextEnabled;
      renderCancellationButton();
      uiMessage("message", nextEnabled ? "已设置到期后停止续订" : "已恢复到期续订");
    }).catch(function (error) {
      if (error === "cancel" || error === "close") {
        return;
      }
      const response = error && error.response && error.response.data;
      uiMessage("message", (response && response.msg) || error.message || "到期续订设置失败");
    }).finally(function () {
      button.removeAttribute("data-landcloud-pending");
      button.style.pointerEvents = "";
    });
  }

  window.getOrderConfig = function () {
    return Promise.resolve({
      data: {
        status: 200,
        msg: "ok",
        data: {
          system_disk: [],
          data_disk: [],
          memory: [],
          cpu: [],
          limit_rule: [],
          config: {},
          backup_config: [],
          snap_config: [],
        },
      },
    });
  };

  function tidyNativeActions() {
    const unsupported = new Set(["救援系统", "退出救援模式"]);
    document.querySelectorAll(".manage-item").forEach(function (item) {
      const button = item.querySelector(".item-top-btn");
      const label = button ? button.textContent.trim() : "";
      if (unsupported.has(label)) {
        if (item.getAttribute("data-landcloud-hidden") !== "1") {
          item.setAttribute("data-landcloud-hidden", "1");
        }
        const column = item.closest(".el-col");
        const target = column || item;
        if (target.style.display !== "none") {
          target.style.display = "none";
        }
      }
    });
    document.querySelectorAll(".country-img").forEach(function (image) {
      image.addEventListener("error", function () {
        image.style.visibility = "hidden";
      });
    });
    renderCancellationButton();
  }

  document.addEventListener("click", function (event) {
    const button = event.target && event.target.closest
      ? event.target.closest(cancellationSelector)
      : null;
    if (!button) {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    toggleCancellation(button);
  }, true);

  document.addEventListener("input", function (event) {
    if (event.target && event.target.closest
      && event.target.closest(".upgrade-dialog")) {
      scheduleUpgradeDisplay();
    }
  }, true);

  document.addEventListener("click", function (event) {
    if (event.target && event.target.closest
      && (event.target.closest(".upgrade-dialog")
        || event.target.closest(".el-select-dropdown__item"))) {
      scheduleUpgradeDisplay();
      window.setTimeout(scheduleUpgradeDisplay, 0);
      window.setTimeout(scheduleUpgradeDisplay, 80);
    }
  }, true);

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", function () {
      tidyNativeActions();
      refreshNativeCredentials();
      scheduleUpgradeDisplay();
    });
  } else {
    tidyNativeActions();
    refreshNativeCredentials();
    scheduleUpgradeDisplay();
  }
  window.setTimeout(refreshNativeCredentials, 0);

  if (window.MutationObserver) {
    let scheduled = false;
    const observer = new MutationObserver(function () {
      if (scheduled) {
        return;
      }
      scheduled = true;
      window.requestAnimationFrame(function () {
        scheduled = false;
        tidyNativeActions();
        adaptNativeUpgradeDisplay();
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
    window.setTimeout(function () {
      observer.disconnect();
    }, 10000);
  }
})();
