(function () {
  'use strict';

  var root = document.getElementById('landcloud-manager');
  if (!root) return;

  var adminRoot = window.location.pathname.split('/').filter(Boolean)[0] || '';
  var state = {
    serverId: 0,
    currency: '',
    plans: [],
    upstreamGroups: [],
    menus: [],
    rows: [],
    groupsLoadedFor: 0,
    expiryBusy: false,
    expiryStopRequested: false,
    updateBusy: false,
    updatePending: null,
    updateCheckedAt: 0
  };
  var el = function (id) { return document.getElementById('lc-' + id); };
  var serverSelect = el('server-select');
  var queryButton = el('query');
  var upstreamGroupSelect = el('upstream-group-select');
  var groupSelect = el('group-select');
  var menuSelect = el('menu-select');
  var bulkPricing = el('bulk-pricing');
  var pricingMode = el('pricing-mode');
  var markupValue = el('markup-value');
  var applyPricing = el('apply-pricing');
  var importButton = el('import');
  var selectAll = el('select-all');
  var status = el('status');
  var importCard = el('import-card');
  var planTableWrap = el('plan-table-wrap');
  var resultCard = el('result-card');
  var resultBox = el('results');
  var expiryStart = el('expiry-start');
  var expiryStop = el('expiry-stop');
  var expiryStatus = el('expiry-status');
  var expiryRows = el('expiry-rows');
  var expiryTableWrap = el('expiry-table-wrap');
  var moduleVersion = el('module-version');
  var updateSource = el('update-source');
  var updateCurrent = el('update-current');
  var updateLatest = el('update-latest');
  var updateChecked = el('update-checked');
  var updateStatus = el('update-status');
  var updateCheck = el('update-check');
  var updateApply = el('update-apply');
  var updatePackage = el('update-package');
  var updateFilename = el('update-filename');
  var updateUpload = el('update-upload');
  var updateUploadStatus = el('update-upload-status');
  var stockSyncState = el('stock-sync-state');
  var stockSyncMessage = el('stock-sync-message');
  var stockSyncLast = el('stock-sync-last');
  var stockSyncNext = el('stock-sync-next');
  var stockSyncServers = el('stock-sync-servers');
  var stockSyncProducts = el('stock-sync-products');
  var stockSyncUpdated = el('stock-sync-updated');
  var stockSyncFailed = el('stock-sync-failed');
  var stockSyncSchedule = el('stock-sync-schedule');
  var stockSyncCommand = el('stock-sync-command');
  var stockSyncCopy = el('stock-sync-copy');
  var stockSyncRun = el('stock-sync-run');
  var stockSyncRefresh = el('stock-sync-refresh');
  var stockSyncCommandText = '';

  el('server-settings').href = '/' + adminRoot + '/server.htm';

  function message(text, kind) {
    status.textContent = text;
    status.className = 'lc-status' + (kind ? ' is-' + kind : '');
  }

  function errorMessage(error) {
    return error && error.message ? error.message : '请求未完成，请重试';
  }

  function api(path, method, data) {
    var options = {
      method: method || 'GET',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    };
    var jwt = window.localStorage ? window.localStorage.getItem('backJwt') : '';
    if (jwt) options.headers.Authorization = 'Bearer ' + jwt;
    if (method === 'POST') {
      var body = new URLSearchParams();
      appendForm(body, data || {}, '');
      options.headers['Content-Type'] = 'application/x-www-form-urlencoded;charset=UTF-8';
      options.body = body.toString();
    }
    return fetch('/' + adminRoot + '/v1/landcloud/' + path, options)
      .then(function (response) {
        return response.json().catch(function () {
          throw new Error('后台响应无效（HTTP ' + response.status + '）');
        });
      })
      .then(function (payload) {
        if (!payload || payload.status !== 200) {
          throw new Error(payload && payload.msg ? payload.msg : '请求未成功');
        }
        return payload.data;
      });
  }

  function appendForm(body, value, prefix) {
    if (value === null || value === undefined) return;
    if (Array.isArray(value)) {
      value.forEach(function (item, index) {
        appendForm(body, item, prefix + '[' + index + ']');
      });
      return;
    }
    if (typeof value === 'object') {
      Object.keys(value).forEach(function (key) {
        appendForm(body, value[key], prefix ? prefix + '[' + key + ']' : key);
      });
      return;
    }
    body.append(prefix, String(value));
  }

  function option(parent, value, label) {
    var item = document.createElement('option');
    item.value = String(value);
    item.textContent = label;
    parent.appendChild(item);
  }

  function productLink(parent, id, label) {
    if (!/^[1-9][0-9]*$/.test(String(id))) return;
    var link = document.createElement('a');
    link.href = '/' + adminRoot + '/product_detail.htm?id=' + id;
    link.textContent = label;
    parent.appendChild(link);
  }

  function productConfigLink(parent, id, label) {
    if (!/^[1-9][0-9]*$/.test(String(id))) return;
    var link = document.createElement('a');
    link.href = '/' + adminRoot + '/product_api.htm?id=' + id;
    link.textContent = label;
    parent.appendChild(link);
  }

  function tag(text, kind) {
    var node = document.createElement('span');
    node.className = 'lc-tag' + (kind ? ' is-' + kind : '');
    node.textContent = text;
    return node;
  }

  function cell(parent, text, className) {
    var node = document.createElement('td');
    if (className) node.className = className;
    node.textContent = text == null ? '' : String(text);
    parent.appendChild(node);
    return node;
  }

  function setBusy(button, busy, busyText, normalText) {
    button.disabled = busy;
    button.textContent = busy ? busyText : normalText;
    if (busy) button.setAttribute('aria-busy', 'true');
    else button.removeAttribute('aria-busy');
  }

  function expiryMessage(text, kind) {
    expiryStatus.textContent = text;
    expiryStatus.className = 'lc-status' + (kind ? ' is-' + kind : '');
  }

  function updateMessage(text, kind) {
    updateStatus.textContent = text;
    updateStatus.className = 'lc-status' + (kind ? ' is-' + kind : '');
  }

  function stockMessage(text, kind) {
    stockSyncMessage.textContent = text;
    stockSyncMessage.className = 'lc-status' + (kind ? ' is-' + kind : '');
  }

  function formatStockTime(seconds) {
    var value = Number(seconds || 0);
    if (!value) return '尚未同步';
    return new Date(value * 1000).toLocaleString('zh-CN', {
      timeZone: 'Asia/Shanghai',
      hour12: false
    });
  }

  function renderStockSync(data) {
    var stateName = String(data.state || 'never');
    stockSyncState.textContent = data.state_label || '状态未知';
    stockSyncState.className = 'lc-tag '
      + (data.healthy ? 'is-good' : (stateName === 'running' ? 'is-warn' : 'is-bad'));
    stockMessage(data.message || '库存同步状态未知', data.healthy ? 'success' : 'error');
    stockSyncLast.textContent = formatStockTime(data.last_finished_at || data.last_started_at);
    stockSyncNext.textContent = Number(data.next_schedule_at || 0)
      ? formatStockTime(data.next_schedule_at)
      : '等待首次同步';
    stockSyncServers.textContent = String(Number(data.server_count || 0));
    stockSyncProducts.textContent = String(Number(data.scanned_product_count || 0));
    stockSyncUpdated.textContent = String(Number(data.updated_count || 0));
    stockSyncFailed.textContent = String(Number(data.failed_count || 0));
    stockSyncSchedule.textContent = data.schedule_label
      || '跟随 IDCsmart 原生 think cron，模块每 15 分钟最多同步一次';
    stockSyncCommandText = data.command || '';
    stockSyncCommand.textContent = stockSyncCommandText || '未生成执行命令';
    stockSyncCopy.disabled = !stockSyncCommandText;
  }

  function loadStockSyncStatus(manual) {
    if (manual) {
      stockSyncRefresh.disabled = true;
      stockSyncRefresh.textContent = '刷新中…';
    }
    return api('stock-sync/status').then(renderStockSync).catch(function (error) {
      stockSyncState.textContent = '读取失败';
      stockSyncState.className = 'lc-tag is-bad';
      stockMessage(errorMessage(error), 'error');
    }).finally(function () {
      stockSyncRefresh.disabled = false;
      stockSyncRefresh.textContent = '刷新状态';
    });
  }

  function runStockSync() {
    stockSyncRun.disabled = true;
    stockSyncRefresh.disabled = true;
    stockSyncRun.textContent = '同步中…';
    stockSyncState.textContent = '正在同步';
    stockSyncState.className = 'lc-tag is-warn';
    stockMessage('正在从已启用接口刷新库存，请稍候…');
    api('stock-sync/run', 'POST', {}).then(function (data) {
      renderStockSync(data);
    }).catch(function (error) {
      stockSyncState.textContent = '同步失败';
      stockSyncState.className = 'lc-tag is-bad';
      stockMessage(errorMessage(error) + ' 原有库存已保留。', 'error');
    }).finally(function () {
      stockSyncRun.disabled = false;
      stockSyncRefresh.disabled = false;
      stockSyncRun.textContent = '立即同步库存';
    });
  }

  function copyStockCommand() {
    if (!stockSyncCommandText) return;
    var done = function () {
      stockSyncCopy.textContent = '已复制';
      window.setTimeout(function () { stockSyncCopy.textContent = '复制命令'; }, 1400);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(stockSyncCommandText).then(done).catch(function () {
        stockMessage('复制失败，请手动选择命令文本。', 'error');
      });
      return;
    }
    var area = document.createElement('textarea');
    area.value = stockSyncCommandText;
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    try {
      document.execCommand('copy');
      done();
    } catch (error) {
      stockMessage('复制失败，请手动选择命令文本。', 'error');
    }
    document.body.removeChild(area);
  }

  function formatUpdateTime(seconds) {
    var value = Number(seconds || 0);
    if (!value) return '尚未检测';
    return new Date(value * 1000).toLocaleString('zh-CN', {
      timeZone: 'Asia/Shanghai',
      hour12: false
    });
  }

  function setModuleVersion(version) {
    var text = version ? 'v' + version : '版本未知';
    moduleVersion.textContent = text;
    updateCurrent.textContent = text;
  }

  function renderUpdateCheck(data) {
    state.updatePending = data;
    state.updateCheckedAt = Number(data.checked_at || Math.floor(Date.now() / 1000));
    setModuleVersion(data.current);
    updateLatest.textContent = data.version ? 'v' + data.version : '未知';
    updateChecked.textContent = formatUpdateTime(state.updateCheckedAt);
    updateSource.textContent = data.source === 'release'
      ? 'GitHub Release'
      : (data.source === 'tag' ? 'GitHub Tag' : '已检测');
    updateSource.className = 'lc-tag ' + (data.upgrade ? 'is-warn' : 'is-good');
    updateApply.disabled = !data.upgrade;
    if (data.upgrade) {
      updateMessage(
        '发现新版本 v' + data.version + '（当前 v' + data.current + '）。升级前会校验安装包、备份当前模块，失败时自动回滚。',
        'success'
      );
    } else {
      updateMessage('当前已是最新版本 v' + data.current + '。', 'success');
    }
    if (data.warning) {
      updateMessage(
        '本次 GitHub 检测失败，显示上次结果：' + data.warning
          + '。最后检测时间 ' + formatUpdateTime(state.updateCheckedAt) + '。',
        'error'
      );
    }
  }

  function checkUpdates(force) {
    if (state.updateBusy) return Promise.resolve();
    state.updateBusy = true;
    updateCheck.disabled = true;
    updateCheck.textContent = '检测中…';
    updateCheck.setAttribute('aria-busy', 'true');
    updateMessage(force ? '正在向 GitHub 检测新版本…' : '正在自动检测新版本…');
    return api('update/check' + (force ? '?force=1' : ''))
      .then(renderUpdateCheck)
      .catch(function (error) {
        state.updatePending = null;
        updateApply.disabled = true;
        updateSource.textContent = '检测失败';
        updateSource.className = 'lc-tag is-bad';
        updateMessage(errorMessage(error), 'error');
      })
      .finally(function () {
        state.updateBusy = false;
        updateCheck.disabled = false;
        updateCheck.textContent = '立即检测';
        updateCheck.removeAttribute('aria-busy');
      });
  }

  function applyUpdate() {
    var pending = state.updatePending;
    if (!pending || !pending.upgrade || state.updateBusy) return;
    if (!window.confirm('确认升级到 v' + pending.version + '？升级前会备份两个 KT 模块目录，失败时自动回滚。')) {
      return;
    }
    state.updateBusy = true;
    updateApply.disabled = true;
    updateCheck.disabled = true;
    updateMessage('正在下载、校验、备份并升级，请勿关闭页面…');
    api('update/apply', 'POST', {}).then(function (data) {
      setModuleVersion(data.version);
      updateLatest.textContent = 'v' + data.version;
      updateSource.textContent = '升级完成';
      updateSource.className = 'lc-tag is-good';
      updateMessage(
        '升级完成：v' + data.version + '。已保留最近 ' + data.backup_retention + ' 份备份，请刷新后台页面。',
        'success'
      );
    }).catch(function (error) {
      updateApply.disabled = false;
      updateMessage(errorMessage(error) + ' 当前模块已回滚或保持不变。', 'error');
    }).finally(function () {
      state.updateBusy = false;
      updateCheck.disabled = false;
    });
  }

  function uploadUpdate() {
    var file = updatePackage.files && updatePackage.files[0];
    if (!file || state.updateBusy) return;
    if (!/\.zip$/i.test(file.name)) {
      updateUploadStatus.textContent = '请选择 .zip 安装包。';
      updateUploadStatus.className = 'lc-manual-update-status is-error';
      return;
    }
    if (file.size > 52428800) {
      updateUploadStatus.textContent = '安装包不能超过 50 MB。';
      updateUploadStatus.className = 'lc-manual-update-status is-error';
      return;
    }
    if (!window.confirm('确认安装“' + file.name + '”？系统会先备份两个模块目录，失败时自动回滚。')) {
      return;
    }
    state.updateBusy = true;
    updateUpload.disabled = true;
    updatePackage.disabled = true;
    updateUploadStatus.className = 'lc-manual-update-status';
    updateUploadStatus.textContent = '正在上传、校验、备份并安装，请勿关闭页面…';
    var body = new FormData();
    body.append('package', file);
    var headers = {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest'
    };
    var jwt = window.localStorage ? window.localStorage.getItem('backJwt') : '';
    if (jwt) headers.Authorization = 'Bearer ' + jwt;
    fetch('/' + adminRoot + '/v1/landcloud/update/upload', {
      method: 'POST',
      headers: headers,
      credentials: 'same-origin',
      body: body
    }).then(function (response) {
      return response.json().catch(function () {
        return { status: response.status, msg: '后台响应无效（HTTP ' + response.status + '）' };
      });
    }).then(function (payload) {
      if (!payload || payload.status !== 200) {
        throw new Error(payload && payload.msg ? payload.msg : '安装失败');
      }
      setModuleVersion(payload.data.version);
      updateLatest.textContent = 'v' + payload.data.version;
      updateSource.textContent = '安装完成';
      updateSource.className = 'lc-tag is-good';
      updateUploadStatus.textContent = '安装完成：v' + payload.data.version
        + (payload.data.same_version ? '（同版本修复）' : '')
        + '。已保留最近 ' + payload.data.backup_retention + ' 份备份，请刷新后台页面。';
      updateUploadStatus.className = 'lc-manual-update-status is-ready';
      updateMessage('手动安装完成：v' + payload.data.version + '，请刷新后台页面。', 'success');
    }).catch(function (error) {
      updateUploadStatus.textContent = errorMessage(error) + ' 当前模块已回滚或保持不变。';
      updateUploadStatus.className = 'lc-manual-update-status is-error';
    }).finally(function () {
      state.updateBusy = false;
      updateUpload.disabled = !(updatePackage.files && updatePackage.files[0]);
      updatePackage.disabled = false;
    });
  }

  function formatExpiry(value) {
    var number = Number(value || 0);
    if (!number) return '未核实';
    return new Date(number * 1000).toLocaleString('zh-CN', {
      timeZone: 'Asia/Shanghai',
      hour12: false
    });
  }

  function formatDifference(seconds) {
    if (seconds === null || seconds === undefined || !Number.isFinite(Number(seconds))) return '—';
    var value = Math.abs(Number(seconds));
    if (value <= 60) return '不超过 60 秒';
    var days = Math.floor(value / 86400);
    var hours = Math.floor((value % 86400) / 3600);
    var minutes = Math.floor((value % 3600) / 60);
    var parts = [];
    if (days) parts.push(days + ' 天');
    if (hours) parts.push(hours + ' 小时');
    if (minutes || (!days && !hours)) parts.push(minutes + ' 分钟');
    return parts.join(' ');
  }

  function expiryRow(row) {
    var tr = document.createElement('tr');
    var who = document.createElement('td');
    var title = document.createElement('strong');
    title.textContent = (row.client_name || '客户') + ' / ' + (row.product_name || '产品');
    who.appendChild(title);
    var detail = document.createElement('small');
    detail.textContent = (row.host_name || ('产品 #' + row.host_id))
      + (row.plan_name ? ' · ' + row.plan_name : '');
    who.appendChild(detail);
    if (Number(row.client_id) > 0) {
      var link = document.createElement('a');
      link.href = '/' + adminRoot + '/host_detail.htm?client_id='
        + Number(row.client_id) + '&id=' + Number(row.host_id);
      link.textContent = '查看产品 #' + row.host_id;
      who.appendChild(link);
    }
    tr.appendChild(who);
    cell(tr, formatExpiry(row.local_expiry));
    cell(tr, formatExpiry(row.upstream_expiry));
    var difference = formatDifference(row.absolute_difference_seconds);
    if (row.earlier_side === 'local') difference += '，本地先到期';
    if (row.earlier_side === 'upstream') difference += '，上游先到期';
    cell(tr, difference);

    var result = document.createElement('td');
    var kind = row.normal ? 'good' : (row.result_code === 'EXPIRY_MISMATCH' ? 'bad' : 'warn');
    result.appendChild(tag(row.result_label, kind));
    if (!row.normal && row.reasons && row.reasons.length) {
      var reason = document.createElement('small');
      reason.textContent = row.reasons.map(function (item) {
        return item.message;
      }).join('；');
      result.appendChild(reason);
    }
    tr.appendChild(result);
    cell(tr, formatExpiry(row.checked_at));
    expiryRows.appendChild(tr);
    expiryTableWrap.hidden = false;
  }

  function showExpiryFailure(hostId, error) {
    var row = {
      host_id: hostId,
      client_id: 0,
      client_name: '产品 #' + hostId,
      product_name: '核对失败',
      host_name: '',
      local_expiry: 0,
      upstream_expiry: null,
      absolute_difference_seconds: null,
      result_code: 'QUERY_UNVERIFIED',
      result_label: '无法核对',
      normal: false,
      reasons: [{ message: errorMessage(error) }],
      checked_at: Math.floor(Date.now() / 1000)
    };
    expiryRow(row);
  }

  function runExpiryCheck() {
    if (state.expiryBusy) return;
    state.expiryBusy = true;
    state.expiryStopRequested = false;
    var checked = 0;
    var normal = 0;
    var mismatched = 0;
    var unverified = 0;
    var after = 0;
    var until = 0;
    var total = 0;
    expiryRows.textContent = '';
    expiryTableWrap.hidden = true;
    expiryStart.disabled = true;
    expiryStop.disabled = false;
    expiryMessage('正在读取待核对产品…');

    function checkHosts(ids) {
      var index = 0;
      function next() {
        if (state.expiryStopRequested || index >= ids.length) return Promise.resolve();
        var hostId = Number(ids[index++]);
        expiryMessage('核对中：已完成 ' + checked + ' / ' + total + ' 台，不一致 '
          + mismatched + ' 台，无法核对 ' + unverified + ' 台。');
        return api('expiry/check/' + hostId).then(function (row) {
          checked++;
          if (row.normal) normal++;
          else if (row.result_code === 'EXPIRY_MISMATCH') mismatched++;
          else unverified++;
          expiryRow(row);
        }).catch(function (error) {
          checked++;
          unverified++;
          showExpiryFailure(hostId, error);
        }).then(next);
      }
      return next();
    }

    // Keep pagination state outside the DOM so stopping never advances it.
    var pageNextAfter = 0;
    function readPage() {
      return api('expiry/inventory?after=' + after + '&until=' + until).then(function (page) {
        until = Number(page.until || 0);
        total = Number(page.total || 0);
        pageNextAfter = Number(page.next_after || 0);
        return page.host_ids || [];
      });
    }

    function realScan() {
      return readPage().then(function (ids) {
        return checkHosts(ids);
      }).then(function () {
        after = pageNextAfter;
        if (after && !state.expiryStopRequested) return realScan();
        return null;
      });
    }

    realScan().then(function () {
      var prefix = state.expiryStopRequested ? '已停止，当前为非完整结果' : '核对完成';
      var conclusion;
      if (!total && !checked) conclusion = '当前没有使用中或已暂停的产品。';
      else if (normal === checked) conclusion = '本次已核对产品均一致。';
      else conclusion = '请处理不一致或无法核对的项目。';
      expiryMessage(prefix + '：已核对 ' + checked + ' / ' + total + ' 台，一致 '
        + normal + ' 台，不一致 ' + mismatched + ' 台，无法核对 ' + unverified
        + ' 台。' + conclusion + '本次没有扣款、续费或修改到期时间。',
      mismatched || unverified ? 'error' : 'success');
    }).catch(function (error) {
      expiryMessage('核对未完成：已查询 ' + checked + ' 台；当前列表只是部分结果，不能据此认定其他产品正常。'
        + errorMessage(error), 'error');
    }).finally(function () {
      state.expiryBusy = false;
      expiryStart.disabled = false;
      expiryStop.disabled = true;
    });
  }

  function clearPlans() {
    state.plans = [];
    state.upstreamGroups = [];
    state.rows = [];
    el('plan-rows').textContent = '';
    importCard.hidden = true;
    resultCard.hidden = true;
    importButton.disabled = true;
    bulkPricing.hidden = true;
    applyPricing.disabled = true;
    selectAll.checked = false;
    el('selection-summary').textContent = '尚未选择套餐';
    upstreamGroupSelect.textContent = '';
    option(upstreamGroupSelect, '', '请选择上游商品组');
    upstreamGroupSelect.disabled = true;
    planTableWrap.hidden = true;
  }

  function renderServers(servers) {
    serverSelect.textContent = '';
    if (!servers.length) {
      option(serverSelect, '', '尚未配置接口');
      serverSelect.disabled = true;
      queryButton.hidden = true;
      message('请先在 IDCsmart 接口管理中新增并启用接口。', 'error');
      return;
    }
    option(serverSelect, '', '请选择供应商');
    servers.forEach(function (server) {
      option(serverSelect, server.id, '#' + server.id + ' ' + server.name);
    });
    serverSelect.disabled = false;
    queryButton.hidden = true;
    message('请选择供应商。');
  }

  function renderMenus(menus, preferredId) {
    state.menus = Array.isArray(menus) ? menus : [];
    menuSelect.textContent = '';
    option(menuSelect, '', '请选择会员中心菜单');
    option(menuSelect, '0', '新建“云服务器”菜单');
    state.menus.forEach(function (menu) {
      option(
        menuSelect,
        menu.id,
        (menu.parent_name ? menu.parent_name + ' / ' : '')
          + menu.name + ' (#' + menu.id + ') · 已关联 '
          + Number(menu.product_count || 0) + ' 件'
      );
    });
    if (preferredId !== null && preferredId !== undefined
      && Array.prototype.some.call(menuSelect.options, function (item) {
        return item.value === String(preferredId);
      })) {
      menuSelect.value = String(preferredId);
    }
    menuSelect.disabled = false;
    updateSelection();
  }

  function loadMenus(preferredId) {
    return api('menus').then(function (menus) {
      renderMenus(menus, preferredId);
      return menus;
    });
  }

  function loadGroups(serverId) {
    if (state.groupsLoadedFor === serverId) return Promise.resolve();
    groupSelect.disabled = true;
    groupSelect.textContent = '';
    option(groupSelect, '', '正在读取商品分组…');
    return api('server/' + serverId + '/groups').then(function (groups) {
      groupSelect.textContent = '';
      if (!groups.length) {
        option(groupSelect, '', '尚未创建二级商品分组');
        return;
      }
      option(groupSelect, '', '请选择商品分组');
      groups.forEach(function (group) {
        option(
          groupSelect,
          group.id,
          (group.parent_name ? group.parent_name + ' / ' : '') + group.name + ' (#' + group.id + ')'
        );
      });
      groupSelect.disabled = false;
      state.groupsLoadedFor = serverId;
    }).catch(function (error) {
      groupSelect.textContent = '';
      option(groupSelect, '', '商品分组读取失败');
      throw error;
    });
  }

  function planState(row) {
    if (row.existing_product_id) {
      return { text: '已导入 #' + row.existing_product_id, kind: 'good' };
    }
    if (row.blocked_reason) return { text: row.blocked_reason, kind: 'warn' };
    if (row.availability_unverified) return { text: '可导入，库存待核验', kind: 'warn' };
    if (Number(row.available) < 1) return { text: '可导入，当前无库存', kind: 'warn' };
    return { text: '可导入，库存 ' + row.available, kind: 'good' };
  }

  function planGroupName(plan) {
    var location = String(plan.location || '').trim();
    return location || '未标注地区';
  }

  function upstreamGroups(plans) {
    var seen = {};
    var groups = [];
    plans.forEach(function (plan) {
      var group = planGroupName(plan);
      if (seen[group]) return;
      seen[group] = true;
      groups.push(group);
    });
    return groups;
  }

  function resetPlanRows() {
    el('plan-rows').textContent = '';
    state.rows = [];
    selectAll.checked = false;
    selectAll.indeterminate = false;
    el('selection-summary').textContent = '尚未选择套餐';
    importButton.disabled = true;
    applyPricing.disabled = true;
  }

  function renderPlanRows(plans) {
    var rows = el('plan-rows');
    if (!plans.length) {
      var emptyRow = document.createElement('tr');
      var empty = cell(emptyRow, '该上游商品组下没有可显示套餐。', 'lc-empty');
      empty.colSpan = 8;
      rows.appendChild(emptyRow);
      updateSelection();
      return;
    }

    plans.forEach(function (plan) {
      var tr = document.createElement('tr');
      var checkCell = document.createElement('td');
      checkCell.className = 'lc-check-column';
      var checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.disabled = !plan.can_import;
      checkbox.setAttribute('aria-label', '选择 ' + plan.default_name);
      checkCell.appendChild(checkbox);
      tr.appendChild(checkCell);

      var packageCell = document.createElement('td');
      var packageName = document.createElement('strong');
      packageName.textContent = plan.location;
      var upstreamName = document.createElement('small');
      upstreamName.textContent = plan.upstream_name;
      packageCell.appendChild(packageName);
      packageCell.appendChild(upstreamName);
      tr.appendChild(packageCell);

      var specs = [plan.cpu, plan.memory, plan.disk, plan.bandwidth, plan.traffic].filter(Boolean);
      if (plan.compute_preset_count > 0) {
        specs.push('购买配置 ' + plan.compute_preset_count + ' 种');
      } else if (plan.compute_upgrade_enabled) {
        specs.push('支持配置升级');
      }
      cell(tr, specs.join(' / '));
      cell(tr, plan.period);
      cell(
        tr,
        '首购 ' + plan.currency + ' ' + plan.initial_price + ' / 续费 ' + plan.currency + ' ' + plan.renewal_price,
        'lc-price'
      );

      var nameCell = document.createElement('td');
      var nameInput = document.createElement('input');
      nameInput.type = 'text';
      nameInput.maxLength = 120;
      nameInput.value = plan.existing_product_id ? plan.existing_product_name : plan.default_name;
      nameInput.disabled = !!plan.existing_product_id;
      nameInput.setAttribute('aria-label', plan.location + ' 本站商品名');
      nameCell.appendChild(nameInput);
      tr.appendChild(nameCell);

      var priceCell = document.createElement('td');
      var priceWrap = document.createElement('div');
      priceWrap.className = 'lc-price-input';
      var currencyLabel = document.createElement('span');
      currencyLabel.textContent = state.currency;
      var priceInput = document.createElement('input');
      priceInput.type = 'number';
      priceInput.min = '0.01';
      priceInput.max = '999999.99';
      priceInput.step = '0.01';
      priceInput.value = plan.existing_product_id ? plan.existing_product_price : plan.initial_price;
      priceInput.disabled = !!plan.existing_product_id;
      priceInput.setAttribute('aria-label', plan.default_name + ' 本站售价');
      priceWrap.appendChild(currencyLabel);
      priceWrap.appendChild(priceInput);
      priceCell.appendChild(priceWrap);
      tr.appendChild(priceCell);

      var stateCell = document.createElement('td');
      var stateTag = planState(plan);
      stateCell.appendChild(tag(stateTag.text, stateTag.kind));
      if (plan.existing_product_id) {
        var linkWrap = document.createElement('div');
        linkWrap.className = 'lc-product-link';
        productLink(linkWrap, plan.existing_product_id, '商品 #' + plan.existing_product_id);
        linkWrap.appendChild(document.createTextNode(' · '));
        productConfigLink(linkWrap, plan.existing_product_id, '编辑规格');
        stateCell.appendChild(linkWrap);
      }
      tr.appendChild(stateCell);

      rows.appendChild(tr);
      var row = {
        plan: plan,
        tr: tr,
        checkbox: checkbox,
        name: nameInput,
        price: priceInput,
        pricing: null
      };
      state.rows.push(row);
      priceInput.addEventListener('input', function () {
        row.pricing = null;
      });
      checkbox.addEventListener('change', updateSelection);
    });
    updateSelection();
  }

  function renderPlans(data) {
    state.currency = data.currency || '';
    el('currency').textContent = state.currency || '币种未设置';
    state.plans = Array.isArray(data.plans) ? data.plans : [];
    state.upstreamGroups = upstreamGroups(state.plans);
    resetPlanRows();
    importCard.hidden = false;
    updatePricingControl();
    bulkPricing.hidden = true;

    upstreamGroupSelect.textContent = '';
    if (!state.plans.length) {
      option(upstreamGroupSelect, '', '上游没有返回套餐');
      upstreamGroupSelect.disabled = true;
      planTableWrap.hidden = true;
      return;
    }

    option(upstreamGroupSelect, '', '请选择上游商品组');
    state.upstreamGroups.forEach(function (group) {
      var count = state.plans.filter(function (plan) {
        return planGroupName(plan) === group;
      }).length;
      option(upstreamGroupSelect, group, group + ' · ' + count + ' 个套餐');
    });
    upstreamGroupSelect.disabled = false;
    planTableWrap.hidden = true;
  }

  function renderSelectedGroupPlans() {
    var selectedGroup = upstreamGroupSelect.value;
    resetPlanRows();
    if (!selectedGroup) {
      planTableWrap.hidden = true;
      bulkPricing.hidden = true;
      return;
    }
    var plans = state.plans.filter(function (plan) {
      return planGroupName(plan) === selectedGroup;
    });
    planTableWrap.hidden = false;
    bulkPricing.hidden = false;
    renderPlanRows(plans);
  }

  function updatePricingControl() {
    var percent = pricingMode.value === 'percent';
    el('markup-label').textContent = percent ? '加价比例' : '加价金额';
    el('markup-unit').textContent = percent ? '%' : (state.currency || 'CNY');
    markupValue.max = percent ? '10000' : '999999.99';
  }

  function applySelectedPricing() {
    var selected = state.rows.filter(function (row) {
      return row.checkbox.checked && !row.checkbox.disabled;
    });
    if (!selected.length) {
      message('请先勾选套餐。', 'error');
      return;
    }

    var markup = Number(markupValue.value);
    if (!Number.isFinite(markup) || markup < 0) {
      message('加价数值不能小于 0。', 'error');
      return;
    }

    var percent = pricingMode.value === 'percent';
    var invalid = null;
    var updates = [];
    selected.forEach(function (row) {
      var base = Number(row.plan.initial_price);
      if (!Number.isFinite(base) || base < 0) {
        invalid = row.plan.default_name;
        return;
      }
      var price = percent ? base * (1 + markup / 100) : base + markup;
      updates.push({
        row: row,
        price: (Math.round((price + Number.EPSILON) * 100) / 100).toFixed(2)
      });
    });

    if (invalid) {
      message('“' + invalid + '”的上游首购价格无效，未应用计价。', 'error');
      return;
    }
    updates.forEach(function (update) {
      update.row.price.value = update.price;
      update.row.pricing = {
        mode: percent ? 'percent' : 'fixed',
        value: markup
      };
    });
    message(
      '已将 ' + (percent ? markup + '% 加价' : (state.currency || 'CNY') + ' ' + markup + ' 固定加价')
        + '应用到 ' + selected.length + ' 个已选套餐。',
      'success'
    );
    updateSelection();
  }

  function updateSelection() {
    var available = state.rows.filter(function (row) { return !row.checkbox.disabled; });
    var selected = state.rows.filter(function (row) { return row.checkbox.checked && !row.checkbox.disabled; });
    selectAll.checked = available.length > 0 && selected.length === available.length;
    selectAll.indeterminate = selected.length > 0 && selected.length < available.length;
    el('selection-summary').textContent = selected.length
      ? '已选 ' + selected.length + ' 个套餐'
      : '尚未选择套餐';
    importButton.disabled = !selected.length
      || !Number(groupSelect.value || 0)
      || menuSelect.value === '';
    applyPricing.disabled = !selected.length;
  }

  function loadOptions() {
    message('正在初始化模块与商品分组…');
    return api('initialize', 'POST', {}).then(function () {
      return api('options');
    }).then(function (data) {
      state.currency = data.currency_code || '';
      el('currency').textContent = state.currency || '币种未设置';
      renderServers(data.servers || []);
      renderMenus(data.menus || []);
    });
  }

  function queryPlans(keepResult) {
    var serverId = Number(serverSelect.value || 0);
    if (!serverId) return;
    if (keepResult) {
      resetPlanRows();
      importCard.hidden = true;
      planTableWrap.hidden = true;
    } else {
      clearPlans();
    }
    queryButton.disabled = true;
    serverSelect.disabled = true;
    setBusy(queryButton, true, '查询中…', '重新查询');
    message('正在读取套餐，请稍候…');
    return loadGroups(serverId).catch(function () {
      return null;
    }).then(function () {
      return api('server/' + serverId + '/plans');
    }).then(function (data) {
      state.serverId = serverId;
      renderPlans(data);
      message(
        '查询完成：共 ' + state.upstreamGroups.length + ' 个上游商品组、'
          + state.plans.length + ' 个套餐。',
        'success'
      );
    }).catch(function (error) {
      clearPlans();
      message(errorMessage(error), 'error');
    }).finally(function () {
      queryButton.disabled = false;
      serverSelect.disabled = false;
      setBusy(queryButton, false, '', '重新查询');
    });
  }

  function selectedPayload() {
    var selected = state.rows.filter(function (row) {
      return row.checkbox.checked && !row.checkbox.disabled;
    });
    if (!selected.length) throw new Error('请先勾选要导入的套餐');
    return selected.map(function (row) {
      var name = row.name.value.trim();
      var price = row.price.value.trim();
      if (!name) throw new Error('请填写“' + row.plan.default_name + '”的本站商品名');
      if (!/^(0|[1-9][0-9]{0,5})(\.[0-9]{1,2})?$/.test(price) || Number(price) <= 0) {
        throw new Error('“' + name + '”的本站售价需大于 0，且最多两位小数');
      }
      var payload = {
        plan_id: row.plan.id,
        name: name,
        sale_price: price
      };
      if (row.pricing) {
        payload.pricing_mode = row.pricing.mode;
        payload.pricing_value = row.pricing.value;
      }
      return payload;
    });
  }

  function importSelected() {
    var groupId = Number(groupSelect.value || 0);
    var menuValue = menuSelect.value;
    var menuId = Number(menuValue || 0);
    if (!groupId) {
      message('请选择导入到哪个二级商品分组。', 'error');
      return;
    }
    if (menuValue === '' || !Number.isInteger(menuId) || menuId < 0) {
      message('请选择会员中心菜单，或选择新建“云服务器”菜单。', 'error');
      return;
    }
    var items;
    try {
      items = selectedPayload();
    } catch (error) {
      message(errorMessage(error), 'error');
      return;
    }
    if (!window.confirm('确认导入 ' + items.length + ' 个原生服务器商品？导入只创建本站商品，不会采购或扣费。')) {
      return;
    }
    setBusy(importButton, true, '导入中…', '确认导入');
    groupSelect.disabled = true;
    menuSelect.disabled = true;
    message('正在创建 IDCsmart 原生商品…');
    api('server/' + state.serverId + '/import', 'POST', {
      product_group_id: groupId,
      menu_id: menuId,
      items: items
    }).then(function (data) {
      resultCard.hidden = false;
      resultBox.textContent = '';
      data.items.forEach(function (item) {
        var line = document.createElement('p');
        line.textContent = item.action === 'created'
          ? '已创建：' + item.product_name + '（商品 #' + item.product_id + '）'
          : '已导入过，保留原商品：' + item.product_name + '（商品 #' + item.product_id + '）';
        productLink(line, item.product_id, ' 前往商品管理');
        line.appendChild(document.createTextNode(' · '));
        productConfigLink(line, item.product_id, '编辑规格');
        resultBox.appendChild(line);
      });
      var completion = '导入完成：新建 ' + data.created_count + ' 件，已有 '
        + data.existing_count + ' 件；已关联会员中心菜单“'
        + ((data.menu && data.menu.name) || '云服务器') + '”。';
      return Promise.all([
        queryPlans(true),
        loadMenus(data.menu ? data.menu.id : menuId)
      ]).then(function () {
        message(completion, 'success');
      }).catch(function () {
        message(completion + ' 已导入商品保持不变，刷新列表失败，请重新查询。', 'success');
      });
    }).catch(function (error) {
      message(errorMessage(error), 'error');
    }).finally(function () {
      groupSelect.disabled = false;
      menuSelect.disabled = false;
      setBusy(importButton, false, '', '确认导入');
      updateSelection();
    });
  }

  serverSelect.addEventListener('change', function () {
    var id = Number(serverSelect.value || 0);
    clearPlans();
    queryButton.hidden = !id;
    if (id) {
      state.serverId = id;
      queryPlans(false);
    } else {
      state.serverId = 0;
      message('请选择供应商。');
    }
  });
  upstreamGroupSelect.addEventListener('change', renderSelectedGroupPlans);
  groupSelect.addEventListener('change', updateSelection);
  menuSelect.addEventListener('change', updateSelection);
  pricingMode.addEventListener('change', updatePricingControl);
  applyPricing.addEventListener('click', applySelectedPricing);
  selectAll.addEventListener('change', function () {
    state.rows.forEach(function (row) {
      if (!row.checkbox.disabled) row.checkbox.checked = selectAll.checked;
    });
    updateSelection();
  });
  queryButton.addEventListener('click', function () { queryPlans(false); });
  importButton.addEventListener('click', importSelected);
  expiryStart.addEventListener('click', runExpiryCheck);
  expiryStop.addEventListener('click', function () {
    if (!state.expiryBusy) return;
    state.expiryStopRequested = true;
    expiryStop.disabled = true;
    expiryMessage('正在停止，等待当前这台查询结束后不会继续请求下一台。');
  });
  updateCheck.addEventListener('click', function () { checkUpdates(true); });
  updateApply.addEventListener('click', applyUpdate);
  updatePackage.addEventListener('change', function () {
    var file = updatePackage.files && updatePackage.files[0];
    updateFilename.textContent = file ? file.name : '尚未选择文件';
    updateUpload.disabled = !file;
    updateUploadStatus.className = 'lc-manual-update-status';
    updateUploadStatus.textContent = file
      ? '确认后将校验 ZIP、备份当前模块并安装。'
      : '仅超级管理员可操作，安装包最大 50 MB。';
  });
  updateUpload.addEventListener('click', uploadUpdate);
  stockSyncRun.addEventListener('click', runStockSync);
  stockSyncRefresh.addEventListener('click', function () { loadStockSyncStatus(true); });
  stockSyncCopy.addEventListener('click', copyStockCommand);
  loadOptions().then(function () {
    loadStockSyncStatus(false);
  }, function (error) {
    queryButton.hidden = true;
    message(errorMessage(error), 'error');
    loadStockSyncStatus(false);
  });
  checkUpdates(false);
  window.setInterval(function () {
    if (!document.hidden) checkUpdates(false);
  }, 30 * 60 * 1000);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden
      && Math.floor(Date.now() / 1000) - state.updateCheckedAt >= 30 * 60) {
      checkUpdates(false);
    }
  });
}());
