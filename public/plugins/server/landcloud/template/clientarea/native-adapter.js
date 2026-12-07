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
    const unsupported = new Set(["升级", "升降级", "救援系统", "退出救援模式"]);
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

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", tidyNativeActions);
  } else {
    tidyNativeActions();
  }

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
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
    window.setTimeout(function () {
      observer.disconnect();
    }, 10000);
  }
})();
