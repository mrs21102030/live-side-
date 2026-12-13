/* AutoWebix backend bridge: connects dashboards to PHP/MySQL APIs.
   Every number and list shown in the dashboards comes from these API
   bundles — there is no demo data path. */
(function () {
  "use strict";
  var csrfCache = null;
  var googleClientId = "";
  function getCsrf() {
    if (csrfCache) return Promise.resolve(csrfCache);
    return fetch("backend/api/csrf.php", { credentials: "same-origin" })
      .then(function (r) { return r.json(); })
      .then(function (j) { csrfCache = (j && j.csrf) || ""; googleClientId = (j && j.google_client_id) || ""; return csrfCache; })
      .catch(function () { return ""; });
  }
  function api(path, data) {
    var attempt = function (csrf) {
      var fd = new FormData();
      Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
      fd.append("csrf", csrf);
      return fetch(path, { method: "POST", body: fd, credentials: "same-origin" });
    };
    return getCsrf().then(attempt).then(function (r) {
      // CSRF tokens rotate on sign-in/password change: refresh once and retry.
      if (r.status === 419) {
        csrfCache = null;
        return getCsrf().then(attempt).then(function (r2) { return r2.json(); });
      }
      return r.json();
    });
  }
  function get(path) {
    return fetch(path, { credentials: "same-origin" }).then(function (r) { return r.json(); });
  }
  window.RSBackend = { api: api, get: get };

  function fmtDate(iso) {
    if (!iso) return "";
    var d = new Date(String(iso).replace(" ", "T"));
    if (isNaN(d)) return String(iso);
    var months = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec"];
    var hh = d.getHours(), mm = String(d.getMinutes()).padStart(2, "0");
    var ap = hh >= 12 ? "PM" : "AM"; hh = hh % 12 || 12;
    return months[d.getMonth()] + " " + String(d.getDate()).padStart(2, "0") + ", " + d.getFullYear() + " · " + hh + ":" + mm + " " + ap;
  }
  function fmtSize(n) {
    n = Number(n || 0);
    if (n >= 1048576) return (n / 1048576).toFixed(1) + " MB";
    return Math.max(1, Math.round(n / 1024)) + " KB";
  }
  // The file chosen in a chat attach input (dashboard binders keep the
  // File object on state so polling re-renders cannot lose it).
  function pickedChatFile(ids) {
    if (typeof state !== "undefined" && state.pendingAttachmentFile) return state.pendingAttachmentFile;
    if (typeof state !== "undefined" && state.pendingChatFile) return state.pendingChatFile;
    for (var i = 0; i < ids.length; i++) {
      var el = document.getElementById(ids[i]);
      if (el && el.files && el.files[0]) return el.files[0];
    }
    return null;
  }
  function clearChatFile(ids) {
    if (typeof state !== "undefined") { state.pendingAttachment = null; state.pendingAttachmentFile = null; state.pendingChatAttachment = null; state.pendingChatFile = null; }
    ids.forEach(function (id) { var el = document.getElementById(id); if (el) el.value = ""; });
  }
  function fmtMoney(n) {
    n = Number(n || 0);
    return "$" + n.toLocaleString("en-US", { maximumFractionDigits: 0 });
  }
  function toast(msg) { if (typeof showToast === "function") showToast(msg); }

  /* ---------------- Google Sign-In (Google Identity Services) ---------------- */
  function showAuthMsg(text, ok) {
    var m = document.getElementById("authMsg");
    if (m) { m.className = "auth-msg " + (ok ? "ok" : "error"); m.textContent = text; }
  }
  function googleSignIn(credential) {
    if (!credential) return;
    api("backend/api/auth.php?action=google", { credential: credential }).then(function (j) {
      if (j && j.ok) {
        try { sessionStorage.setItem("ro_client_auth", "1"); } catch (err) {}
        showAuthMsg("Signed in with Google! Redirecting to your AutoWebix portal...", true);
        setTimeout(function () { window.location.href = j.redirect || "/client-dashboard"; }, 500);
      } else {
        showAuthMsg((j && j.error) || "Google sign-in failed. Please try again or use email and password.", false);
      }
    }).catch(function () { showAuthMsg("Network error. Please try again.", false); });
  }
  window.AWGoogleSignIn = googleSignIn;
  function initGoogle() {
    var wrap = document.querySelector("[data-aw-google]");
    if (!wrap) return;
    getCsrf().then(function () {
      // No client_id configured: keep the Google area fully hidden and
      // never load Google's script (no broken UI, no console errors).
      if (!googleClientId) { wrap.hidden = true; return; }
      wrap.hidden = false;
      var s = document.createElement("script");
      s.src = "https://accounts.google.com/gsi/client";
      s.async = true; s.defer = true;
      s.onload = function () {
        if (!window.google || !google.accounts || !google.accounts.id) { wrap.hidden = true; return; }
        google.accounts.id.initialize({
          client_id: googleClientId,
          callback: function (resp) { googleSignIn(resp && resp.credential); }
        });
        var el = document.getElementById("awGoogleBtn");
        if (!el) return;
        var shell = el.closest(".aw-google-shell") || el;
        var w = Math.min(400, shell.clientWidth || el.clientWidth || 400);
        google.accounts.id.renderButton(el, {
          type: "standard", theme: "outline", size: "large",
          text: el.getAttribute("data-text") || "continue_with",
          shape: "rectangular", logo_alignment: "center", width: w
        });
      };
      s.onerror = function () { wrap.hidden = true; };
      document.head.appendChild(s);
    }).catch(function () { wrap.hidden = true; });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initGoogle);
  else initGoogle();

  /* ---------------- Live auto-refresh (no manual reload needed) ----------------
     Chat views refresh every 5s; every other view (projects, leads,
     clients, counters) refreshes every 10s. Polling pauses while a modal
     is open or the user is typing, and chat drafts are preserved. */
  var pollTimer = null, lastAdminSig = null, lastClientSig = null, lastAdminSnap = null, lastClientSnap = null;
  function modalOpen() {
    var ov = document.getElementById("modalOverlay");
    return !!(ov && !ov.classList.contains("hidden"));
  }
  function userBusy() {
    var a = document.activeElement;
    return !!(a && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName) && a.value && a.id !== "adminChatInput" && a.id !== "chatInput");
  }
  var tickCount = 0;
  function chatVisible() {
    var el = document.getElementById("adminChatMessages") || document.getElementById("chatThread");
    return !!(el && el.offsetParent !== null);
  }
  function scrollChatToBottom() {
    var el = document.getElementById("adminChatMessages") || document.getElementById("chatThread");
    if (el) el.scrollTop = el.scrollHeight;
  }
  function startPolling(kind) {
    if (pollTimer) return;
    var tick = function () {
      if (document.hidden || modalOpen() || userBusy()) return;
      tickCount++;
      var chat = chatVisible();
      if (!chat && tickCount % 2 !== 0) return; // full refresh every ~10s, chat every 5s
      var before = kind === "admin" ? lastAdminSig : lastClientSig;
      var draftEl = document.getElementById("adminChatInput") || document.getElementById("chatInput");
      var draft = draftEl ? draftEl.value : "";
      var draftFocus = draftEl && document.activeElement === draftEl;
      // Preserve scroll positions across silent re-renders so the view never jumps.
      var msEl = document.getElementById("mainScroll") || document.getElementById("mainScrollArea");
      var msTop = msEl ? msEl.scrollTop : 0;
      var thEl = document.getElementById("adminChatMessages") || document.getElementById("chatThread");
      var thTop = thEl ? thEl.scrollTop : 0;
      var thNearBottom = thEl ? (thEl.scrollHeight - thEl.scrollTop - thEl.clientHeight < 80) : true;
      var done = function () {
        var after = kind === "admin" ? lastAdminSig : lastClientSig;
        var el2 = document.getElementById("adminChatInput") || document.getElementById("chatInput");
        if (el2 && draft) { el2.value = draft; el2.dispatchEvent(new Event("input", { bubbles: true })); }
        if (el2 && draftFocus) el2.focus();
        var ms2 = document.getElementById("mainScroll") || document.getElementById("mainScrollArea");
        if (ms2 && msTop > 0 && ms2.scrollTop !== msTop) ms2.scrollTop = msTop;
        if (chat && after !== before) scrollChatToBottom();
        else if (chat && !thNearBottom) { var th2 = document.getElementById("adminChatMessages") || document.getElementById("chatThread"); if (th2) th2.scrollTop = thTop; }
      };
      if (kind === "admin") loadAdmin(true).then(done); else loadClient(true).then(done);
    };
    pollTimer = setInterval(tick, 5000);
    document.addEventListener("visibilitychange", function () { if (!document.hidden) { tickCount = 1; tick(); } });
  }

  /* ---------------- ADMIN ---------------- */
  function computeMetrics(j) {
    // Real per-window metrics computed from the bundle rows (no demo series).
    var leads = j.leads || [], clients = j.clients || [], invoices = j.invoices || [];
    var now = Date.now();
    var dayMs = 86400000;
    var parse = function (v) { var d = new Date(String(v || "").replace(" ", "T")); return isNaN(d) ? 0 : d.getTime(); };
    var windows = { "7D": 7, "30D": 30, "90D": 90, "1Y": 365 };
    var out = {};
    Object.keys(windows).forEach(function (tf) {
      var days = windows[tf];
      var from = now - days * dayMs;
      var buckets = tf === "7D" ? 7 : tf === "30D" ? 10 : tf === "90D" ? 9 : 12;
      var bucketMs = (days * dayMs) / buckets;
      var labels = [], revData = [], leadData = [];
      var months = ["Jan","Feb","Mar","Apr","May","Jun","Jul","Aug","Sep","Oct","Nov","Dec"];
      for (var i = 0; i < buckets; i++) {
        var t0 = from + i * bucketMs;
        var d = new Date(t0);
        labels.push(tf === "1Y" ? months[d.getMonth()] : (months[d.getMonth()] + " " + d.getDate()));
        revData.push(0); leadData.push(0);
      }
      var paidWin = 0, pendWin = 0;
      invoices.forEach(function (inv) {
        var t = parse(inv.created_at);
        if (t < from) return;
        if (inv.status === "paid") paidWin += Number(inv.amount || 0); else pendWin += Number(inv.amount || 0);
        if (inv.status === "paid") {
          var bi = Math.min(buckets - 1, Math.floor((t - from) / bucketMs));
          revData[bi] += Number(inv.amount || 0);
        }
      });
      var leadsWin = 0;
      leads.forEach(function (l) {
        var t = parse(l.created_at);
        if (t < from) return;
        leadsWin++;
        var bi = Math.min(buckets - 1, Math.floor((t - from) / bucketMs));
        leadData[bi]++;
      });
      var newClientsWin = clients.filter(function (c) { return parse(c.created_at) >= from; }).length;
      out[tf] = {
        revenue: fmtMoney(paidWin + pendWin),
        paid: fmtMoney(paidWin), pending: fmtMoney(pendWin),
        clients: String(clients.length),
        newClients: "+" + newClientsWin + " new in period",
        leads: String(leadsWin),
        leadsNew: String(leads.filter(function (l) { return l.status === "New"; }).length),
        labels: labels, revData: revData, leadData: leadData
      };
    });
    return out;
  }

  function loadAdmin(silent) {
    return get("backend/api/admin.php").then(function (j) {
      if (!j || !j.ok) {
        // Role separation at page level: a client session belongs on the
        // client dashboard; an expired admin session returns to the Admin Login.
        get("backend/api/auth.php?action=me").then(function (m) {
          if (m && m.ok && m.user && m.user.role !== "admin") window.location.replace("/client-dashboard");
          else if ((!m || !m.ok) && document.body.classList.contains("ro-admin-authed")) { try { sessionStorage.removeItem("ro_admin_auth"); } catch (err) {} window.location.replace("/admin-login"); }
        }).catch(function () {});
        return;
      }
      var s = j.stats || {};
      state.liveStats = s;
      if (j.admin) { state.admin.name = j.admin.name; state.admin.email = j.admin.email; state.admin.phone = j.admin.phone || ""; }

      var repliesByLead = {};
      (j.lead_replies || []).slice().reverse().forEach(function (r) {
        (repliesByLead[r.lead_id] = repliesByLead[r.lead_id] || []).push({ date: fmtDate(r.created_at), text: r.body });
      });
      state.formSubmissions = (j.leads || []).map(function (l) {
        return {
          id: "F-" + l.id, dbId: l.id,
          formType: l.source === "quote" ? "Quote Form" : "Main Contact Form",
          sourcePage: l.source === "quote" ? "Sidebar Quote" : (l.source === "contact" ? "Contact Page" : "Website Form"),
          name: l.name, email: l.email, phone: l.phone || "",
          service: l.service || "",
          isoDate: String(l.created_at || "").slice(0, 10),
          date: fmtDate(l.created_at),
          status: l.status,
          message: l.message || "",
          replies: repliesByLead[l.id] || []
        };
      });

      var invByUser = {};
      (j.invoices || []).forEach(function (inv) { (invByUser[inv.user_id] = invByUser[inv.user_id] || []).push(inv); });
      var projByUser = {};
      (j.projects || []).forEach(function (p) { (projByUser[p.user_id] = projByUser[p.user_id] || []).push(p); });
      var notesByUser = {};
      (j.notes || []).forEach(function (n) { (notesByUser[n.user_id] = notesByUser[n.user_id] || []).push(n); });

      state.projectsList = (j.projects || []).map(function (p) {
        return {
          id: "PRJ-" + p.id, dbId: p.id, userId: p.user_id,
          clientName: p.client_name || "", clientEmail: p.client_email || "",
          title: p.title, service: p.service || "", status: p.status,
          progress: Number(p.progress || 0), summary: p.summary || "",
          deadline: p.deadline || "",
          createdIso: String(p.created_at || "").slice(0, 10),
          updatedIso: String(p.updated_at || p.created_at || "").slice(0, 10),
          updatedLabel: fmtDate(p.updated_at || p.created_at)
        };
      });

      state.clientsList = (j.clients || []).map(function (c) {
        var invs = invByUser[c.id] || [];
        var projs = projByUser[c.id] || [];
        var activeProj = projs.some(function (p) { return p.status !== "Completed" && p.status !== "Delivered"; });
        return {
          id: "CL-" + c.id, dbId: c.id, name: c.name, company: c.company || "", city: c.city || "",
          email: c.email, phone: c.phone || "",
          service: projs.length ? (projs[0].service || projs[0].title) : "",
          joinedIso: String(c.created_at || "").slice(0, 10),
          joinedMonth: fmtDate(c.created_at).slice(0, 8),
          joinedDate: fmtDate(c.created_at),
          paidNum: Number(c.paid_total || 0), pendingNum: Number(c.pending_total || 0),
          totalPaid: fmtMoney(c.paid_total), pending: fmtMoney(c.pending_total),
          projectCount: Number(c.project_count || projs.length),
          projects: projs.map(function (p) {
            return { id: "PRJ-" + p.id, dbId: p.id, title: p.title, service: p.service || "", status: p.status, progress: Number(p.progress || 0), deadline: p.deadline || "" };
          }),
          status: activeProj ? "Active" : (projs.length ? "Completed" : "Onboarding"),
          notes: (notesByUser[c.id] || []).map(function (n) {
            return { id: "NT-" + n.id, dbId: n.id, date: String(n.created_at || "").slice(0, 10), text: n.body };
          }),
          builtItems: invs.map(function (inv) {
            return { id: "BI-" + inv.id, dbId: inv.id, projectId: inv.project_id || null, title: inv.title || "Project invoice", amount: Number(inv.amount), date: String(inv.created_at || "").slice(0, 10), dueDate: inv.due_date || "", paid: inv.status === "paid" };
          })
        };
      });

      state.subscribersList = (j.subscribers || []).map(function (sb) {
        return { id: "SUB-" + sb.id, dbId: sb.id, email: sb.email, isoDate: String(sb.created_at || "").slice(0, 10), date: fmtDate(sb.created_at) };
      });

      var threads = {};
      (j.messages || []).slice().reverse().forEach(function (m) {
        var key = m.user_id;
        if (!threads[key]) {
          var client = (j.clients || []).find(function (c) { return Number(c.id) === Number(m.user_id); }) || {};
          var projs = projByUser[m.user_id] || [];
          threads[key] = {
            id: "CHT-" + m.user_id, dbUserId: m.user_id,
            clientName: m.client_name || client.name || "Client",
            phone: client.phone || "", email: client.email || "", company: client.company || "",
            project: projs.length ? projs[0].title : "",
            unread: 0, lastTime: "", lastTs: "", messages: []
          };
        }
        threads[key].messages.push({
          dbId: m.id,
          sender: m.sender === "team" ? "admin" : "client",
          time: fmtDate(m.created_at), text: m.body,
          subject: m.subject || "", status: m.status || "",
          isChange: m.subject === "Change request",
          attachment: m.attachment_name ? { name: m.attachment_name, size: fmtSize(m.attachment_size), mime: m.attachment_mime || "" } : null
        });
        threads[key].lastTime = fmtDate(m.created_at);
        threads[key].lastTs = String(m.created_at || "");
        if (m.sender === "client" && !Number(m.is_read)) threads[key].unread++;
      });
      // Every registered client gets a chat thread, even before their first
      // message, so a fresh sign-up appears in the chat list on the next poll.
      (j.clients || []).forEach(function (c) {
        if (threads[c.id]) return;
        var projs = projByUser[c.id] || [];
        threads[c.id] = {
          id: "CHT-" + c.id, dbUserId: c.id,
          clientName: c.name || "Client",
          phone: c.phone || "", email: c.email || "", company: c.company || "",
          project: projs.length ? projs[0].title : "",
          unread: 0, lastTime: fmtDate(c.created_at), lastTs: String(c.created_at || ""), messages: []
        };
      });
      state.chatThreads = Object.values(threads).sort(function (a, b) {
        return String(b.lastTs || "").localeCompare(String(a.lastTs || ""));
      });
      if (state.chatThreads.length && !state.chatThreads.some(function (t) { return t.id === state.activeChatId; })) state.activeChatId = state.chatThreads[0].id;

      state.metricsByTf = computeMetrics(j);

      var setBadge = function (id, val) { var el = document.getElementById(id); if (el && el.textContent !== val) el.textContent = val; };
      setBadge("navBadgeClients", String(s.clients_total || 0));
      setBadge("navBadgeProjects", String(s.projects_active || 0));
      setBadge("navBadgeForms", String(s.leads_new || 0));
      setBadge("navBadgeChat", String(s.messages_unread || 0));

      var maxMsgId = (j.messages || []).reduce(function (mx, m) { return Math.max(mx, Number(m.id || 0)); }, 0);
      /* Signature covers everything the views render, so a real change
         (lead status, invoice paid, project edit) re-renders exactly once
         and an unchanged bundle never touches the DOM. */
      var sig = JSON.stringify([
        s.leads_total || 0, s.leads_new || 0, s.messages_unread || 0, s.clients_total || 0,
        (j.messages || []).length, maxMsgId, s.projects_total || 0, s.subscribers_total || 0,
        s.change_requests_open || 0, s.revenue_paid || 0, s.revenue_pending || 0,
        state.formSubmissions.map(function (f) { return f.dbId + ":" + f.status + ":" + f.replies.length; }).join(","),
        state.projectsList.map(function (p) { return p.dbId + ":" + p.progress + ":" + p.status + ":" + p.title; }).join(","),
        state.clientsList.map(function (c) { return c.dbId + ":" + c.paidNum + ":" + c.pendingNum + ":" + c.projectCount; }).join(","),
        state.chatThreads.map(function (t) { return t.dbUserId + ":" + t.messages.length + ":" + t.unread; }).join(",")
      ]);
      if (silent && lastAdminSig !== null && sig !== lastAdminSig) {
        var prev = lastAdminSnap || {};
        if ((s.clients_total || 0) > (prev.clients || 0)) toast("New client registered — see Clients & Chat");
        else if ((s.leads_total || 0) > (prev.leads || 0)) toast("New enquiry received — check All Website Forms");
        else if ((j.messages || []).length > (prev.msgs || 0)) toast("New chat message received");
        else if ((s.subscribers_total || 0) > (prev.subs || 0)) toast("New subscriber joined the list");
        else toast("Dashboard updated with new activity");
      }
      lastAdminSnap = { leads: s.leads_total || 0, clients: s.clients_total || 0, msgs: (j.messages || []).length, subs: s.subscribers_total || 0 };
      var adminChanged = !silent || lastAdminSig === null || sig !== lastAdminSig;
      lastAdminSig = sig;
      if (adminChanged && typeof render === "function") { window.__awSilentRender = !!silent; render(); }
      if (typeof syncSidebarAndLoginAdmin === "function") syncSidebarAndLoginAdmin();
      startPolling("admin");
      if (j.admin && j.admin.name) {
        var nmEl = document.getElementById("sidebarAdminName");
        if (nmEl) nmEl.textContent = j.admin.name;
      }
      // Viewing a thread marks its client messages read (badge clears live).
      if (state.activeView === "chat") {
        var th = state.chatThreads.find(function (t) { return t.id === state.activeChatId; });
        if (th && th.unread > 0) {
          th.unread = 0;
          api("backend/api/admin.php?action=messages-read", { user_id: th.dbUserId }).catch(function () {});
        }
      }
    }).catch(function () {});
  }
  window.RSLoadAdmin = loadAdmin;

  /* ---------------- CLIENT ---------------- */
  function parseChange(m) {
    var body = String(m.body || "");
    var title = body.replace(/^Change request:\s*/i, "").split("\n")[0].trim() || "Change request";
    var projMatch = body.match(/Project:\s*PRJ-(\d+)/i);
    var priMatch = body.match(/Priority:\s*(\w+)/i);
    var details = body.split(/\n\s*\n/).slice(1).join("\n\n").trim();
    if (!details) details = body.split("\n").filter(function (ln) { return !/^(Change request:|Project:|Priority:)/i.test(ln.trim()); }).join("\n").trim();
    return {
      id: "CH-" + m.id, dbId: m.id, title: title, details: details,
      projectDbId: projMatch ? Number(projMatch[1]) : null,
      priority: priMatch ? priMatch[1] : "Normal",
      status: m.status || "Pending Review",
      date: String(m.created_at || "").slice(0, 10), cost: 0
    };
  }

  function loadClient(silent) {
    return get("backend/api/client.php").then(function (j) {
      if (!j || !j.ok) {
        // Role separation at page level: admins go to the admin dashboard,
        // everyone else (logged out / expired) goes to login.
        if (j && j.code === "admin_session") { window.location.replace("/admin-dashboard"); return; }
        get("backend/api/auth.php?action=me").then(function (m) {
          if (m && m.ok && m.user && m.user.role === "admin") window.location.replace("/admin-dashboard");
          else window.location.replace("/login");
        }).catch(function () { window.location.replace("/login"); });
        return;
      }
      try { sessionStorage.setItem("ro_client_auth", "1"); } catch (err) {}
      var u = j.user || {};
      state.client.name = u.name || state.client.name;
      state.client.email = u.email || state.client.email;
      state.client.phone = u.phone || "";
      state.client.company = u.company || "";
      state.client.city = u.city || "";
      state.client.whatsapp = u.phone || state.client.whatsapp;

      var invByProj = {};
      (j.invoices || []).forEach(function (inv) { (invByProj[inv.project_id || 0] = invByProj[inv.project_id || 0] || []).push(inv); });
      var changes = (j.messages || []).filter(function (m) { return m.subject === "Change request"; }).map(parseChange);
      var changesByProj = {};
      changes.forEach(function (c) { if (c.projectDbId) (changesByProj[c.projectDbId] = changesByProj[c.projectDbId] || []).push(c); });

      var realProjects = (j.projects || []).map(function (p) {
        var invs = invByProj[p.id] || [];
        var total = invs.reduce(function (a, i) { return a + Number(i.amount); }, 0);
        var paid = invs.filter(function (i) { return i.status === "paid"; }).reduce(function (a, i) { return a + Number(i.amount); }, 0);
        return {
          id: "PRJ-" + p.id, dbId: p.id, name: p.title, category: p.service || "Project",
          status: p.status, progress: Number(p.progress || 0),
          investment: total, paid: paid, due: Math.max(0, total - paid),
          startDate: String(p.created_at || "").slice(0, 10),
          deliveryDate: p.deadline ? fmtDate(p.deadline).split(" · ")[0] : "To be confirmed",
          deadlineIso: p.deadline || "",
          updatedLabel: fmtDate(p.updated_at || p.created_at),
          summary: p.summary || "Project updates will appear here as work progresses.",
          changes: (changesByProj[p.id] || []).slice().reverse(),
          invoices: invs.map(function (inv) {
            return { id: "INV-" + inv.id, title: inv.title || "Invoice", amount: Number(inv.amount), status: inv.status, dueDate: inv.due_date || "", date: String(inv.created_at || "").slice(0, 10) };
          })
        };
      });
      state.realProjectCount = realProjects.length;
      state.projects = realProjects.length ? realProjects : [{
        id: "PRJ-NEW", name: "No projects yet", category: "Getting started", status: "Pending Review", progress: 0,
        investment: 0, paid: 0, due: 0, startDate: "", deliveryDate: "To be confirmed",
        summary: "Welcome to AutoWebix! Your projects will appear here once our team starts your first project. Use the Messages tab or request a change to get started.",
        changes: changes.slice().reverse(), invoices: []
      }];
      var keepSel = state.selectedProjectId;
      state.selectedProjectId = state.projects.some(function (x) { return x.id === keepSel; }) ? keepSel : state.projects[0].id;

      state.messages = (j.messages || []).map(function (m) {
        return { id: "M-" + m.id, dbId: m.id, sender: m.sender === "team" ? "team" : "client", name: m.sender === "team" ? "AutoWebix Team" : "You", time: fmtDate(m.created_at), text: m.body, subject: m.subject || "", status: m.status || "", attachment: m.attachment_name ? { name: m.attachment_name, size: fmtSize(m.attachment_size), mime: m.attachment_mime || "" } : null };
      });

      state.enquiries = (j.enquiries || []).map(function (e) {
        return {
          id: "ENQ-" + e.id, dbId: e.id, service: e.service || "General enquiry",
          message: e.message || "", source: e.source === "quote" ? "Quote request" : "Website enquiry",
          status: e.status, date: fmtDate(e.created_at), isoDate: String(e.created_at || "").slice(0, 10)
        };
      });

      var unread = Number(j.unread || 0);
      var setBadge = function (id, val, hideZero) {
        var el = document.getElementById(id);
        if (!el) return;
        if (el.textContent !== val) el.textContent = val;
        if (hideZero) { var d = Number(val) > 0 ? "" : "none"; if (el.style.display !== d) el.style.display = d; }
      };
      setBadge("navBadgeProj", String(realProjects.length), false);
      setBadge("navBadgeMsg", String(unread), true);
      state.unreadCount = unread;

      var maxMsgId2 = state.messages.reduce(function (mx, m) { return Math.max(mx, Number(m.dbId || 0)); }, 0);
      var sig2 = JSON.stringify([
        state.messages.length, maxMsgId2, unread,
        state.projects.map(function (x) { return x.id + ":" + x.progress + ":" + x.status + ":" + x.due + ":" + x.name; }).join(","),
        state.enquiries.map(function (e) { return e.dbId + ":" + e.status; }).join(","),
        changes.map(function (c) { return c.dbId + ":" + c.status; }).join(","),
        (j.invoices || []).map(function (i) { return i.id + ":" + i.status + ":" + i.amount; }).join(",")
      ]);
      if (silent && lastClientSig !== null && sig2 !== lastClientSig) {
        var prevMsgs = lastClientSnap ? lastClientSnap.msgs : 0;
        toast(state.messages.length > prevMsgs ? "New message from AutoWebix Team" : "Your project was updated");
      }
      lastClientSnap = { msgs: state.messages.length };
      var clientChanged = !silent || lastClientSig === null || sig2 !== lastClientSig;
      lastClientSig = sig2;
      if (clientChanged && typeof render === "function") { window.__awSilentRender = !!silent; render(); }
      startPolling("client");
      // Reading the thread clears the unread badge (server-side, so it
      // stays cleared across devices and reloads).
      if (state.activeView === "messages" && unread > 0) {
        setBadge("navBadgeMsg", "0", true);
        state.unreadCount = 0;
        api("backend/api/client.php?action=messages-read", {}).catch(function () {});
      }
    }).catch(function () {});
  }
  window.RSLoadClient = loadClient;

  /* ---------------- Intercepts (capture phase, before local handlers) ---------------- */
  document.addEventListener("submit", function (e) {
    var form = e.target;
    if (!form || !form.id) return;
    if (form.id === "chatForm") {
      e.preventDefault(); e.stopPropagation();
      var inp = document.getElementById("chatInput");
      var txt = inp ? inp.value.trim() : "";
      var file = pickedChatFile(["clientAttachImg", "clientAttachVid", "clientAttachFile"]);
      if (!txt && !file) return;
      var payload = { body: txt };
      if (file) payload.attachment = file;
      api("backend/api/client.php?action=message", payload).then(function (j) {
        if (j && j.ok) { toast("Sent to AutoWebix team"); clearChatFile(["clientAttachImg", "clientAttachVid", "clientAttachFile"]); if (inp) inp.value = ""; loadClient(); }
        else toast((j && j.error) || "Could not send. Please try again.");
      });
    }
    if (form.id === "reqChangeForm") {
      e.preventDefault(); e.stopPropagation();
      var title = (document.getElementById("rcTitle") || {}).value || "";
      var details = (document.getElementById("rcDetails") || {}).value || "";
      var priority = (document.getElementById("rcPriority") || {}).value || "Normal";
      var sel = document.getElementById("rcProjId");
      var proj = sel ? sel.value : "";
      api("backend/api/client.php?action=change-request", { title: title.trim(), details: details.trim(), project: proj, priority: priority }).then(function (j) {
        if (j && j.ok) { toast("Change request submitted to AutoWebix team!"); if (typeof closeModal === "function") closeModal(); loadClient(); }
        else toast((j && j.error) || "Could not submit. Please try again.");
      });
    }
    if (form.id === "adminChatForm") {
      e.preventDefault(); e.stopPropagation();
      var inp2 = document.getElementById("adminChatInput");
      var txt2 = inp2 ? inp2.value.trim() : "";
      var th = (state.chatThreads || []).find(function (t) { return t.id === state.activeChatId; });
      var file2 = pickedChatFile(["adminAttachImg", "adminAttachVid", "adminAttachFile"]);
      if ((!txt2 && !file2) || !th) return;
      var payload2 = { user_id: th.dbUserId, body: txt2 };
      if (file2) payload2.attachment = file2;
      api("backend/api/admin.php?action=message-send", payload2).then(function (j) {
        if (j && j.ok) { toast("Message sent"); clearChatFile(["adminAttachImg", "adminAttachVid", "adminAttachFile"]); if (inp2) inp2.value = ""; loadAdmin(); }
        else toast((j && j.error) || "Could not send. Please try again.");
      });
    }
    if (form.id === "formDetailReplyForm") {
      e.preventDefault(); e.stopPropagation();
      var fd = new FormData(form);
      var body = String(fd.get("replyText") || "").trim();
      var fid = window.__rsFid;
      var f = (state.formSubmissions || []).find(function (x) { return x.id === fid; });
      if (!f || !body) return;
      api("backend/api/admin.php?action=lead-reply", { id: f.dbId, body: body }).then(function (j) {
        if (j && j.ok) {
          toast("Reply sent to " + f.email);
          loadAdmin().then(function () { if (typeof openFormDetailModal === "function") openFormDetailModal(fid); });
        } else toast((j && j.error) || "Could not send reply.");
      });
    }
  }, true);

  document.addEventListener("click", function (e) {
    var el = e.target.closest ? e.target.closest("#saveClientProfBtn,#saveClientPwdBtn,#signOutBtn,#deleteFormItemBtn,#convertLeadBtn") : null;
    if (!el) return;
    if (el.id === "saveClientProfBtn") {
      e.preventDefault(); e.stopPropagation();
      var name = (document.getElementById("cpName") || {}).value || "";
      var phone = (document.getElementById("cpPhone") || {}).value || "";
      var company = (document.getElementById("cpCompany") || {}).value || "";
      var city = (document.getElementById("cpCity") || {}).value || "";
      api("backend/api/client.php?action=profile", { name: name.trim(), phone: phone.trim(), company: company.trim(), city: city.trim() }).then(function (j) {
        toast(j && j.ok ? "Profile updated" : ((j && j.error) || "Could not update profile."));
        if (j && j.ok) loadClient();
      });
    }
    if (el.id === "saveClientPwdBtn") {
      e.preventDefault(); e.stopPropagation();
      var cur = (document.getElementById("cpCurPwd") || {}).value || "";
      var nw = (document.getElementById("cpNewPwd") || {}).value || "";
      api("backend/api/client.php?action=password", { current: cur, next: nw }).then(function (j) {
        toast(j && j.ok ? "Password updated successfully" : ((j && j.error) || "Could not update password."));
      });
    }
    if (el.id === "signOutBtn") {
      e.preventDefault(); e.stopPropagation();
      api("backend/api/auth.php?action=logout", {}).then(function () {
        try { sessionStorage.removeItem("ro_client_auth"); sessionStorage.removeItem("ro_admin_auth"); } catch (err) {}
        // Separate portals: admin sign-out lands on the Admin Login page.
        window.location.href = document.getElementById("adminLoginScreen") ? "/admin-login" : "/login";
      });
    }
    if (el.id === "deleteFormItemBtn") {
      e.preventDefault(); e.stopPropagation();
      var f = (state.formSubmissions || []).find(function (x) { return x.id === window.__rsFid; });
      if (!f) return;
      api("backend/api/admin.php?action=lead-delete", { id: f.dbId }).then(function (j) {
        if (j && j.ok) { toast("Submission deleted"); if (typeof closeModal === "function") closeModal(); loadAdmin(); }
        else toast((j && j.error) || "Could not delete.");
      });
    }
    if (el.id === "convertLeadBtn") {
      e.preventDefault(); e.stopPropagation();
      var f2 = (state.formSubmissions || []).find(function (x) { return x.id === window.__rsFid; });
      if (!f2) return;
      api("backend/api/admin.php?action=lead-convert", { id: f2.dbId }).then(function (j) {
        if (j && j.ok) { toast(j.message || "Client account created — welcome email sent"); if (typeof closeModal === "function") closeModal(); loadAdmin(); }
        else toast((j && j.error) || "Could not convert lead.");
      });
    }
  }, true);

  document.addEventListener("change", function (e) {
    if (e.target && e.target.id === "modalFormStatusSel") {
      e.stopPropagation();
      var f = (state.formSubmissions || []).find(function (x) { return x.id === window.__rsFid; });
      if (!f) return;
      var status = e.target.value;
      f.status = status;
      api("backend/api/admin.php?action=lead-status", { id: f.dbId, status: status }).then(function (j) {
        toast(j && j.ok ? "Status updated" : ((j && j.error) || "Could not update status."));
        loadAdmin();
      });
    }
  }, true);

  // Admin session restore (bridge loads after the dashboard inline script)
  if (typeof state !== "undefined" && state.admin && document.getElementById("adminLoginScreen")) {
    get("backend/api/auth.php?action=me").then(function (j) {
      if (j && j.ok && j.user && j.user.role === "admin") {
        var loginScr = document.getElementById("adminLoginScreen");
        document.body.classList.add("ro-admin-authed");
        if (loginScr) { loginScr.classList.add("hidden"); loginScr.classList.remove("flex"); }
        state.admin.name = j.user.name; state.admin.email = j.user.email;
        loadAdmin();
      } else if (j && j.ok && j.user) {
        // Client session on the admin page: send them to their own dashboard.
        window.location.replace("/client-dashboard");
      } else {
        // No valid admin session: the separate Admin Login page is the door.
        try { sessionStorage.removeItem("ro_admin_auth"); } catch (err) {}
        window.location.replace("/admin-login");
      }
    }).catch(function () {});
  }

  // Track which lead modal is open
  if (typeof openFormDetailModal === "function") {
    var origOpen = openFormDetailModal;
    window.openFormDetailModal = function (fid) { window.__rsFid = fid; return origOpen(fid); };
  }
})();
