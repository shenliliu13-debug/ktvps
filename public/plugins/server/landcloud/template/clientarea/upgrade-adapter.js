(function () {
  "use strict";

  function hostId(value) {
    const id = Number(value || 0);
    if (id < 1) {
      throw new Error("产品实例不存在");
    }
    return id;
  }

  window.syncUpgradePrice = function (id, params) {
    return Axios.post(`/landcloud/${hostId(id)}/upgrade/quote`, params)
      .then(function (response) {
        const body = response && response.data ? response.data : {};
        if (body.status !== 200 || !body.data) {
          return Promise.reject({ data: body });
        }
        return {
          data: {
            status: 200,
            msg: body.msg || "ok",
            data: {
              price: Number(body.data.price),
            },
          },
        };
      });
  };

  window.upgradeConfigHost = function (id, params) {
    return Axios.post(`/landcloud/${hostId(id)}/upgrade/order`, params);
  };
})();
