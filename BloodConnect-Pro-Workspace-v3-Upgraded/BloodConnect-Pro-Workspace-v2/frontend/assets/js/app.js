const API_URL = window.BLOODCONNECT_API_URL || "../backend/api/index.php?route=";
const GROUPS = ["A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-"];
const COMPONENTS = ["Whole Blood", "RBC", "Platelets", "Plasma"];
let csrfToken = null;
const state = { user: null, dashboard: null, requests: [], inventory: [], audit: [], camps: [], profile: null, map: [], mapInstance: null, mapMarkers: [], mapOrigin: null, authMode: "login" };
const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
const escapeHtml = value => String(value ?? "").replace(/[&<>"']/g, char => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[char]));
const roleLabel = role => ({ donor: "Donor", requester: "Requester", staff: "Hospital staff", admin: "Admin" }[role] || "Guest");

async function api(route, method = "GET", data = null) {
  const options = { method, credentials: "include", headers: { Accept: "application/json" } };
  if (method !== "GET" && method !== "HEAD") {
    if (!csrfToken) {
      const tokenResponse = await fetch(API_URL + "auth/csrf", { credentials: "include", headers: { Accept: "application/json" } });
      if (!tokenResponse.ok) throw new Error("Could not initialize the security session. Refresh the page.");
      csrfToken = (await tokenResponse.json()).csrf_token;
    }
    options.headers["X-CSRF-Token"] = csrfToken;
  }
  if (data !== null) {
    options.headers["Content-Type"] = "application/json";
    options.body = JSON.stringify(data);
  }
  let response;
  try {
    response = await fetch(API_URL + route, options);
  } catch {
    throw new Error("Cannot reach BloodConnect. Open the frontend through XAMPP/Apache so the PHP API is available.");
  }
  let result;
  try {
    result = await response.json();
  } catch {
    throw new Error("The server returned an unreadable response. Check that PHP is enabled in XAMPP.");
  }
  if (!response.ok) throw new Error(result.error || `Request failed (${response.status}).`);
  return result;
}

function toast(message, type = "success") {
  const item = document.createElement("div");
  item.className = `toast ${type}`;
  item.textContent = message;
  $("#toastRegion").append(item);
  window.setTimeout(() => item.remove(), 4300);
}

function formValues(form) {
  const data = Object.fromEntries(new FormData(form).entries());
  for (const key of ["units", "age", "slots_total"]) {
    if (data[key] !== undefined && data[key] !== "") data[key] = Number(data[key]);
  }
  return data;
}

function setSelectOptions() {
  $$(".blood-options").forEach(select => {
    const multiple = select.multiple;
    select.innerHTML = GROUPS.map(group => `<option value="${group}">${group}</option>`).join("");
    if (!multiple) select.value = "O+";
  });
  $$(".component-options").forEach(select => {
    select.innerHTML = COMPONENTS.map(component => `<option value="${escapeHtml(component)}">${escapeHtml(component)}</option>`).join("");
  });
}

function showPage(name) {
  const known = ["overview", "requests", "inventory", "donors", "camps", "map", "guide"];
  if (!known.includes(name)) name = "overview";
  $$(".page").forEach(page => page.classList.toggle("active", page.id === `page-${name}`));
  $$(".nav-link").forEach(link => link.classList.toggle("active", link.dataset.page === name));
  $("#pageTitle").textContent = name === "donors" ? "Donor hub" : name === "map" ? "Nearby map" : name === "guide" ? "Donation guide" : name[0].toUpperCase() + name.slice(1);
  $("#sidebar").classList.remove("open");
  if (name === "map") window.setTimeout(() => state.mapInstance?.invalidateSize(), 100);
}

function bindNavigation() {
  document.addEventListener("click", event => {
    const pageButton = event.target.closest("[data-page]");
    if (pageButton) {
      event.preventDefault();
      showPage(pageButton.dataset.page);
    }
    const action = event.target.closest("[data-action]")?.dataset.action;
    if (action === "new-request") openRequestDialog();
  });
  $("#mobileMenu").addEventListener("click", () => $("#sidebar").classList.toggle("open"));
  $("#refreshButton").addEventListener("click", () => refreshData(true));
}

function renderUser() {
  const user = state.user;
  $("#userLabel").textContent = user ? user.name : "Guest";
  $("#userAvatar").textContent = user ? (user.name.trim()[0] || "U").toUpperCase() : "G";
  const switcher = $("#roleSwitcher");
  switcher.hidden = !user || user.roles.length < 2;
  switcher.innerHTML = user ? user.roles.map(role => `<option value="${escapeHtml(role)}">${escapeHtml(roleLabel(role))}</option>`).join("") : "";
  if (user) switcher.value = user.role;
  $("#inventoryTools").hidden = !user || !["staff", "admin"].includes(user.role);
  $("#campTools").hidden = !user || !["staff", "admin"].includes(user.role);
  $("#passVerifyPanel").hidden = !user || !["staff", "admin"].includes(user.role);
  $("#adminRoleTools").hidden = !user || user.role !== "admin";
  $("#notificationButton").disabled = !user;
  if (!user) $("#notificationButton").setAttribute("title", "Sign in to view notifications");
}

async function updateRole(role) {
  try {
    const result = await api("auth/switch-role", "POST", { role });
    state.user = result.user;
    renderUser();
    await refreshData();
    toast(`Workspace role switched to ${roleLabel(role)}.`);
  } catch (error) {
    toast(error.message, "error");
  }
}

function requestCard(request, options = {}) {
  const urgency = request.urgency.toLowerCase();
  const status = request.status;
  const user = state.user;
  const actions = [];
  if (user?.role === "donor" && status === "open" && !request.my_response && options.donorActions !== false) {
    actions.push(`<button class="request-action accept" data-respond="accept" data-id="${request.id}">Accept</button>`);
    actions.push(`<button class="request-action decline" data-respond="decline" data-id="${request.id}">Decline</button>`);
  }
  if (user && (user.role === "staff" || user.role === "admin" || request.can_manage) && ["open", "accepted"].includes(status)) {
    actions.push(`<button class="request-action" data-fulfill="${request.id}">Fulfilled</button>`);
  }
  if (user && (user.role === "staff" || user.role === "admin" || request.can_manage) && status === "open") {
    actions.push(`<button class="request-action" data-matches="${request.id}">Matches</button>`);
  }
  const canShowRequesterContact = request.contact && (user?.role === "donor" || user?.role === "staff" || user?.role === "admin");
  const contact = canShowRequesterContact
    ? `<div class="request-contact">Requester contact: <strong>${escapeHtml(request.contact.name)}</strong> · <a href="tel:${escapeHtml(request.contact.phone)}">${escapeHtml(request.contact.phone)}</a></div>`
    : "";
  const acceptedDonor = request.accepted_donor && (user?.role === "staff" || user?.role === "admin" || request.can_manage)
    ? `<div class="request-contact">Accepted donor: <strong>${escapeHtml(request.accepted_donor.name)}</strong> · <a href="tel:${escapeHtml(request.accepted_donor.phone)}">${escapeHtml(request.accepted_donor.phone)}</a> · ${escapeHtml(request.accepted_donor.area)}, ${escapeHtml(request.accepted_donor.city)}</div>`
    : "";
  const personalResponse = user?.role === "donor" && request.my_response === "decline"
    ? '<span class="status-pill">Declined by you</span>'
    : "";
  const requester = request.requester_name ? ` · ${escapeHtml(request.requester_name)}` : "";
  return `<article class="request-card">
    <div class="blood-mark">${escapeHtml(request.blood_group)}</div>
    <div class="request-info"><div class="request-title">${escapeHtml(request.patient)}</div>
      <div class="request-meta"><span>${escapeHtml(request.hospital)}</span><span>⌖ ${escapeHtml(request.area)}, ${escapeHtml(request.city)}</span><span>${Number(request.units)} ${Number(request.units) === 1 ? "unit" : "units"}</span>${request.created_at ? `<span>${dateRelative(request.created_at)}</span>` : ""}${request.requester_name && user?.role !== "donor" ? `<span>${requester.replace(" · ", "")}</span>` : ""}</div>
    </div>
    <div class="request-actions"><span class="urgency-pill ${urgency}">${escapeHtml(request.urgency)}</span><span class="status-pill ${escapeHtml(status)}">${escapeHtml(status)}</span>${personalResponse}${actions.join("")}</div>${contact}${acceptedDonor}
  </article>`;
}

function dateRelative(value) {
  const date = new Date(value.replace(" ", "T") + (value.includes("Z") ? "" : "Z"));
  if (Number.isNaN(date.getTime())) return "";
  const hours = Math.max(0, Math.round((Date.now() - date.getTime()) / 3600000));
  if (hours < 1) return "Just now";
  if (hours < 24) return `${hours}h ago`;
  return `${Math.floor(hours / 24)}d ago`;
}

function renderRequests() {
  const sorted = [...state.requests].sort((a, b) => ["Critical", "Urgent", "Routine"].indexOf(a.urgency) - ["Critical", "Urgent", "Routine"].indexOf(b.urgency));
  const openCount = sorted.filter(item => item.status === "open").length;
  $("#requestNavCount").textContent = openCount;
  const cards = sorted.map(item => requestCard(item)).join("");
  $("#overviewRequests").innerHTML = cards ? sorted.slice(0, 3).map(item => requestCard(item, { donorActions: true })).join("") : '<div class="empty-state">No active requests right now. Thanks for being here.</div>';
  $("#allRequests").innerHTML = cards || '<div class="panel empty-state">No open requests at the moment.</div>';
  const donorRequests = state.user?.role === "donor"
    ? sorted.filter(item => (item.status === "open" && item.my_response !== "decline" && (!state.profile || compatibleGroups(state.profile.blood_group, item.blood_group))) || item.contact)
    : [];
  $("#donorRequests").innerHTML = donorRequests.length
    ? donorRequests.map(item => requestCard(item)).join("")
    : `<div class="empty-state">${state.user?.role === "donor" ? "No current matching requests. We’ll show compatible requests here." : "Sign in with a donor account to see compatible requests and respond."}</div>`;
  const critical = sorted.filter(item => item.urgency === "Critical" && item.status === "open").length;
  $("#urgentHeadline").textContent = critical ? `${critical} critical ${critical === 1 ? "request needs" : "requests need"} community support.` : "Help can be closer than you think.";
  $("#urgentSubline").textContent = critical ? "Eligible, compatible donors can accept a request to coordinate directly." : "See verified requests, available inventory and nearby donation camps in one place.";
}

function compatibleGroups(donor, recipient) {
  const aboDonor = donor.slice(0, -1), aboRecipient = recipient.slice(0, -1);
  const abo = aboDonor === "O" || aboDonor === aboRecipient || (["A", "B"].includes(aboDonor) && aboRecipient === "AB");
  return abo && (donor.endsWith("-") || recipient.endsWith("+"));
}

function countByGroup() {
  const totals = Object.fromEntries(GROUPS.map(group => [group, 0]));
  for (const batch of state.inventory) totals[batch.blood_group] = (totals[batch.blood_group] || 0) + Number(batch.units);
  return totals;
}

function renderDashboard() {
  if (!state.dashboard) return;
  const stats = state.dashboard.stats;
  $("#statDonors").textContent = stats.available_donors;
  $("#statRequests").textContent = stats.open_requests;
  $("#statUnits").textContent = stats.inventory_units;
  $("#statCamps").textContent = stats.upcoming_camps;
  const totals = countByGroup();
  $("#bloodGroupSnapshot").innerHTML = GROUPS.map(group => `<div class="group-tile ${totals[group] < 5 ? "low" : ""}"><strong>${group}</strong><span>${totals[group]}</span></div>`).join("");
  const camp = state.camps[0];
  $("#nextCamp").innerHTML = camp ? campFeature(camp) : '<div class="empty-state">No upcoming camps. Check back soon.</div>';
}

function campFeature(camp) {
  const date = new Date(`${camp.camp_date}T12:00:00`);
  return `<article class="camp-feature"><div class="camp-date-box"><strong>${date.getDate()}</strong><small>${date.toLocaleDateString(undefined, { month: "short" })}</small></div><h3>${escapeHtml(camp.title)}</h3><p>${escapeHtml(camp.venue)} · ${escapeHtml(camp.area)}, ${escapeHtml(camp.city)}<br />${Math.max(0, camp.slots_total - camp.booked)} places remaining</p><button class="button button-outline" data-book-camp="${camp.id}">Explore camp <span>→</span></button></article>`;
}

function renderInventory() {
  const sums = {};
  for (const group of GROUPS) for (const component of COMPONENTS) sums[`${group}|${component}`] = 0;
  state.inventory.forEach(batch => { sums[`${batch.blood_group}|${batch.component}`] += Number(batch.units); });
  $("#inventoryGrid").innerHTML = GROUPS.map(group => {
    const components = COMPONENTS.filter(component => sums[`${group}|${component}`] > 0);
    const units = components.reduce((total, component) => total + sums[`${group}|${component}`], 0);
    return `<article class="inventory-card"><div class="inventory-card-header"><strong>${group}</strong><span>${units} ${units === 1 ? "unit" : "units"}</span></div>${components.length ? components.map(component => `<div class="component-line"><span>${escapeHtml(component)}</span><strong class="${sums[`${group}|${component}`] < 5 ? "stock-low" : ""}">${sums[`${group}|${component}`]}u</strong></div>`).join("") : '<div class="component-line"><span>No available stock</span><strong>—</strong></div>'}</article>`;
  }).join("");
  const tbody = $("#expiringTable");
  const expiring = state.inventory.filter(batch => Number(batch.days_left) <= 10).slice(0, 8);
  tbody.innerHTML = expiring.length ? expiring.map(batch => `<tr><td><strong>${escapeHtml(batch.blood_group)}</strong> · ${escapeHtml(batch.component)}</td><td>${batch.units}</td><td class="${batch.days_left <= 5 ? "expiry-soon" : ""}">${batch.days_left}d · ${escapeHtml(batch.expires_on)}</td><td>${escapeHtml(batch.source)}</td></tr>`).join("") : '<tr><td colspan="4">No batches expiring soon.</td></tr>';
  $("#inventoryAudit").innerHTML = state.audit.length ? state.audit.slice(0, 7).map(item => `<div class="activity-item"><span class="activity-symbol">${item.action === "issued" ? "↗" : "＋"}</span><span><strong>${escapeHtml(item.action)}</strong> ${item.units}u ${escapeHtml(item.blood_group)} ${escapeHtml(item.component)}<br /><span>${escapeHtml(item.note)} · ${escapeHtml(item.actor || "System")}</span></span><small>${dateRelative(item.created_at)}</small></div>`).join("") : '<div class="empty-state">No stock history yet.</div>';
}

function renderCamps() {
  $("#campGrid").innerHTML = state.camps.length ? state.camps.map(camp => {
    const date = new Date(`${camp.camp_date}T12:00:00`);
    const remaining = Math.max(0, camp.slots_total - camp.booked);
    return `<article class="camp-card"><div class="camp-date-box"><strong>${date.getDate()}</strong><small>${date.toLocaleDateString(undefined, { month: "short" })}</small></div><div><h2>${escapeHtml(camp.title)}</h2><p>${escapeHtml(camp.venue)}<br />${escapeHtml(camp.area)}, ${escapeHtml(camp.city)} · Organized by ${escapeHtml(camp.organizer)}</p><div class="camp-tags">${(camp.groups_needed || []).map(group => `<span class="camp-tag">${escapeHtml(group)} needed</span>`).join("") || '<span class="camp-tag">All eligible groups welcome</span>'}</div><div class="camp-capacity">${remaining} of ${camp.slots_total} places available</div><button class="button button-outline" data-book-camp="${camp.id}" ${remaining === 0 ? "disabled" : ""}>${remaining ? "Reserve my place" : "Fully booked"} <span>→</span></button></div></article>`;
  }).join("") : '<div class="panel empty-state">No upcoming donation camps have been published.</div>';
}

function renderDonorProfile() {
  const area = $("#donorProfileArea");
  if (!state.user || state.user.role !== "donor") {
    area.innerHTML = '<div class="panel empty-state">Sign in with a donor account to check eligibility, update availability and view your donation history.</div>';
    return;
  }
  const donor = state.profile;
  if (!donor) {
    area.innerHTML = '<div class="panel empty-state">Loading your donor profile…</div>';
    return;
  }
  const nextEligible = donor.last_donation_at ? new Date(`${donor.last_donation_at}T12:00:00`) : null;
  if (nextEligible) nextEligible.setDate(nextEligible.getDate() + 90);
  const history = donor.history.length
    ? donor.history.map(entry => `<div>${escapeHtml(entry.donation_type)} · ${escapeHtml(entry.donated_at)}${entry.note ? ` · ${escapeHtml(entry.note)}` : ""}</div>`).join("")
    : "No recorded donations yet.";
  area.innerHTML = `<section class="donor-profile-card"><div><div class="donor-person"><div class="donor-avatar">${escapeHtml(donor.blood_group)}</div><div><h2>${escapeHtml(state.user.name)}</h2><p>${escapeHtml(donor.area)}, ${escapeHtml(donor.city)} · Donor profile</p></div></div><div class="donor-detail-row"><span>Age<strong>${donor.age}</strong></span><span>Blood group<strong>${escapeHtml(donor.blood_group)}</strong></span><span>90-day cooldown<strong>${donor.eligible ? "Complete" : `Until ${nextEligible?.toLocaleDateString() || "eligible"}`}</strong></span><span>Phone<strong>Private</strong></span></div><div class="history-list"><strong>Donation history</strong>${history}</div></div><div class="donor-status"><span class="eligibility ${donor.eligible ? "" : "cooldown"}">${donor.eligible ? "● Eligible to donate" : "● Cooling down"}</span><label class="toggle"><input id="availabilityToggle" type="checkbox" ${donor.available ? "checked" : ""} ${!donor.eligible ? "disabled" : ""} /><span class="toggle-track"></span><span>${donor.available ? "Available" : "Unavailable"}</span></label><button class="request-action" data-record-donation ${!donor.eligible ? "disabled" : ""}>Record donation</button></div></section>`;
}

function renderNotifications(items) {
  const unread = items.some(item => !item.read_at);
  $("#notificationDot").hidden = !unread;
  $("#notificationList").innerHTML = items.length ? items.map(item => `<div class="notification-item ${item.read_at ? "" : "unread"}" data-notification="${item.id}"><strong>${escapeHtml(item.title)}</strong><p>${escapeHtml(item.message)}</p><small>${dateRelative(item.created_at)}</small></div>`).join("") : '<div class="empty-state">You’re all caught up.</div>';
}

function renderCompatibility() {
  $("#compatibilityTable").innerHTML = GROUPS.map(donor => `<tr><td>${donor}</td>${GROUPS.map(recipient => `<td class="${compatibleGroups(donor, recipient) ? "compat-yes" : "compat-no"}">${compatibleGroups(donor, recipient) ? "✓" : "·"}</td>`).join("")}</tr>`).join("");
}

async function fetchDonorProfile() {
  if (state.user?.role !== "donor") {
    state.profile = null;
    renderDonorProfile();
    return;
  }
  try {
    const result = await api("donor/profile");
    state.profile = result.profile;
  } catch (error) {
    state.profile = null;
    if (!error.message.includes("not permitted")) toast(error.message, "error");
  }
  renderDonorProfile();
}

async function refreshData(showMessage = false) {
  if (state.refreshing) return;
  state.refreshing = true;
  try {
    const [dashboard, requestResult, inventoryResult, campResult] = await Promise.all([
      api("dashboard"), api("requests"), api("inventory"), api("camps"),
    ]);
    state.dashboard = dashboard;
    state.user = dashboard.user;
    state.requests = requestResult.requests;
    state.inventory = inventoryResult.batches;
    state.audit = inventoryResult.audit;
    state.camps = campResult.camps;
    renderUser();
    renderRequests();
    renderDashboard();
    renderInventory();
    renderCamps();
    renderNotifications(dashboard.notifications);
    await fetchDonorProfile();
    renderRequests();
    if (showMessage) toast("Network data refreshed.");
  } catch (error) {
    toast(error.message, "error");
    $("#overviewRequests").innerHTML = `<div class="empty-state">${escapeHtml(error.message)}</div>`;
    $("#allRequests").innerHTML = `<div class="panel empty-state">${escapeHtml(error.message)}</div>`;
  } finally {
    state.refreshing = false;
  }
}

function setAuthMode(mode) {
  state.authMode = mode;
  $$(".auth-tab").forEach(tab => tab.classList.toggle("active", tab.dataset.authMode === mode));
  const signup = mode === "signup";
  $("#signupFields").hidden = !signup;
  $("#authTitle").textContent = signup ? "Create your account" : "Sign in to your account";
  $("#authDescription").textContent = signup ? "Choose your role and securely join the local blood network." : "Coordinate care while keeping personal contact details protected.";
  $("#authSubmit").textContent = signup ? "Create account" : "Sign in";
  $("#authForm").elements.password.autocomplete = signup ? "new-password" : "current-password";
  $("#authForm").elements.name.required = signup;
  $("#authForm").elements.name.disabled = !signup;
  updateDonorSignupFields();
}

function updateDonorSignupFields() {
  const donorMode = state.authMode === "signup" && $("#signupRole").value === "donor";
  $("#donorSignupFields").hidden = !donorMode;
  ["blood_group", "age", "city", "area", "phone"].forEach(name => {
    const control = $("#authForm").elements[name];
    control.required = donorMode;
    control.disabled = !donorMode;
  });
}

function openAuth(mode = "login") {
  setAuthMode(mode);
  $("#authDialog").showModal();
}

function openRequestDialog() {
  if (!state.user) {
    openAuth("login");
    toast("Sign in as a requester or staff member to publish a blood request.", "error");
    return;
  }
  $("#requestDialog").showModal();
}

async function handleAuth(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const data = formValues(form);
  const button = $("#authSubmit");
  button.disabled = true;
  try {
    const route = state.authMode === "signup" ? "auth/signup" : "auth/login";
    const result = await api(route, "POST", data);
    csrfToken = null; // login/signup regenerates the session and its CSRF token
    state.user = result.user;
    $("#authDialog").close();
    form.reset();
    setAuthMode("login");
    await refreshData();
    toast(`Signed in as ${state.user.name}.`);
  } catch (error) {
    toast(error.message, "error");
  } finally {
    button.disabled = false;
  }
}

async function logout() {
  try {
    await api("auth/logout", "POST", {});
    csrfToken = null;
    state.user = null;
    state.profile = null;
    await refreshData();
    toast("You have signed out.");
  } catch (error) {
    toast(error.message, "error");
  }
}

async function handleRequestSubmit(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const button = form.querySelector("button[type=submit],button:not([type])");
  button.disabled = true;
  try {
    const result = await api("requests", "POST", formValues(form));
    $("#requestDialog").close();
    form.reset();
    await refreshData();
    showPage("requests");
    toast(result.message);
  } catch (error) {
    toast(error.message, "error");
  } finally {
    button.disabled = false;
  }
}

async function respondToRequest(button) {
  const requestId = Number(button.dataset.id);
  button.disabled = true;
  try {
    const result = await api("requests/respond", "POST", { request_id: requestId, action: button.dataset.respond });
    await refreshData();
    if (result.contact) toast(`${result.message} Contact: ${result.contact.name}, ${result.contact.phone}`);
    else toast(result.message);
  } catch (error) {
    toast(error.message, "error");
    button.disabled = false;
  }
}

async function fulfillRequest(button) {
  button.disabled = true;
  try {
    await api("requests/fulfill", "POST", { request_id: Number(button.dataset.fulfill) });
    await refreshData();
    toast("Request marked fulfilled.");
  } catch (error) {
    toast(error.message, "error");
    button.disabled = false;
  }
}

async function showMatches(button) {
  button.disabled = true;
  try {
    const result = await api(`matches&request_id=${encodeURIComponent(button.dataset.matches)}`);
    $("#matchesBody").innerHTML = result.matches.length
      ? result.matches.map((match, index) => `<article class="match-result"><span class="match-rank">${String(index + 1).padStart(2, "0")}</span><div><strong>${escapeHtml(match.name)} · ${escapeHtml(match.blood_group)}</strong><small>${escapeHtml(match.area)}, ${escapeHtml(match.city)}</small></div><span class="match-distance">${match.distance_km === null ? "Distance unavailable" : `${match.distance_km} km`}</span></article>`).join("")
      : '<div class="empty-state">No currently eligible compatible donors have shared a location.</div>';
    $("#matchesDialog").showModal();
  } catch (error) {
    toast(error.message, "error");
  } finally {
    button.disabled = false;
  }
}

async function addStock(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const button = form.querySelector("button");
  button.disabled = true;
  try {
    await api("inventory/add", "POST", formValues(form));
    form.reset();
    await refreshData();
    toast("Inventory batch added.");
  } catch (error) {
    toast(error.message, "error");
  } finally {
    button.disabled = false;
  }
}

async function issueStock(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const button = form.querySelector("button");
  button.disabled = true;
  try {
    const result = await api("inventory/issue", "POST", formValues(form));
    form.reset();
    await refreshData();
    toast(`${result.issued} units issued using earliest-expiry-first.`);
  } catch (error) {
    toast(error.message, "error");
  } finally {
    button.disabled = false;
  }
}

async function bookCamp(button) {
  if (!state.user) {
    openAuth("login");
    toast("Sign in to reserve a camp place.", "error");
    return;
  }
  button.disabled = true;
  try {
    const result = await api("camps/book", "POST", { camp_id: Number(button.dataset.bookCamp) });
    openPass(result);
    await refreshData();
    toast("Camp place reserved.");
  } catch (error) {
    toast(error.message, "error");
    button.disabled = false;
  }
}

function openPass(pass) {
  $("#passCampTitle").textContent = pass.camp.title;
  $("#passCampMeta").textContent = `${pass.camp.venue} · ${pass.camp.camp_date} · ${pass.attendee}`;
  $("#passCode").textContent = pass.pass_code;
  $("#passQr").replaceChildren();
  $("#qrFallback").hidden = true;
  if (window.QRCode) {
    new QRCode($("#passQr"), { text: pass.pass_code, width: 158, height: 158, colorDark: "#11221e", colorLight: "#ffffff", correctLevel: QRCode.CorrectLevel.M });
  } else {
    $("#qrFallback").hidden = false;
  }
  $("#passDialog").showModal();
}

async function createCamp(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const data = formValues(form);
  data.groups_needed = [...form.elements.groups_needed.selectedOptions].map(option => option.value);
  const button = form.querySelector("button");
  button.disabled = true;
  try {
    await api("camps", "POST", data);
    form.reset();
    await refreshData();
    toast("Donation camp published.");
  } catch (error) {
    toast(error.message, "error");
  } finally {
    button.disabled = false;
  }
}

async function verifyPass(event) {
  event.preventDefault();
  const form = event.currentTarget;
  const resultElement = $("#verifyResult");
  try {
    const result = await api("camps/verify", "POST", formValues(form));
    resultElement.hidden = false;
    resultElement.textContent = `${result.pass.status === "checked_in" ? "Check-in verified" : "Pass verified"} · ${result.pass.attendee} · ${result.pass.title} · ${result.pass.venue}`;
    form.reset();
  } catch (error) {
    resultElement.hidden = false;
    resultElement.textContent = error.message;
    resultElement.style.color = "#ffadb8";
  }
}

async function toggleAvailability(event) {
  const toggle = event.currentTarget;
  try {
    await api("donor/availability", "POST", { available: toggle.checked });
    await refreshData();
    toast(toggle.checked ? "You are available for compatible requests." : "You are now marked unavailable.");
  } catch (error) {
    toggle.checked = !toggle.checked;
    toast(error.message, "error");
  }
}

async function recordDonation() {
  const note = window.prompt("Optional note for your private donation history:", "");
  if (note === null) return;
  try {
    const result = await api("donor/donation", "POST", { donated_at: new Date().toISOString().slice(0, 10), note });
    await refreshData();
    toast(`Donation recorded. Eligible again after ${result.eligible_after}.`);
  } catch (error) {
    toast(error.message, "error");
  }
}

async function grantRole(event) {
  event.preventDefault();
  const form = event.currentTarget;
  try {
    const result = await api("admin/grant-role", "POST", formValues(form));
    toast(result.message || "Workspace role granted.");
    form.reset();
  } catch (error) {
    toast(error.message, "error");
  }
}

async function toggleNotifications() {
  if (!state.user) {
    openAuth("login");
    return;
  }
  $("#notificationPopover").hidden = !$("#notificationPopover").hidden;
  try {
    const result = await api("notifications");
    renderNotifications(result.notifications);
  } catch (error) {
    toast(error.message, "error");
  }
}

async function markNotification(event) {
  const item = event.target.closest("[data-notification]");
  if (!item || item.classList.contains("unread") === false) return;
  try {
    await api("notifications/read", "POST", { id: Number(item.dataset.notification) });
    item.classList.remove("unread");
    const result = await api("notifications");
    renderNotifications(result.notifications);
  } catch (error) {
    toast(error.message, "error");
  }
}

function mapDirectionUrl(origin, destination) {
  return `https://www.openstreetmap.org/directions?engine=fossgis_osrm_car&route=${encodeURIComponent(`${origin[0]},${origin[1]};${destination[0]},${destination[1]}`)}`;
}

function renderMapLocations() {
  const locations = state.map;
  $("#mapLocations").innerHTML = locations.map((location, index) => {
    const dest = [Number(location.latitude), Number(location.longitude)];
    const hasCoords = Number.isFinite(dest[0]) && Number.isFinite(dest[1]);
    const distance = hasCoords && state.mapOrigin ? haversine(state.mapOrigin[0], state.mapOrigin[1], dest[0], dest[1]) : null;
    const link = !hasCoords ? "" : state.mapOrigin
      ? `<a target="_blank" rel="noopener noreferrer" href="${mapDirectionUrl(state.mapOrigin, dest)}">Route ↗</a>`
      : `<a target="_blank" rel="noopener noreferrer" href="https://www.openstreetmap.org/?mlat=${dest[0]}&amp;mlon=${dest[1]}#map=16/${dest[0]}/${dest[1]}">View ↗</a>`;
    const matchCount = location.matching_donors ? ` · ${location.matching_donors} eligible area match${location.matching_donors === 1 ? "" : "es"}` : "";
    return `<div class="map-location"><span class="map-kind ${location.kind === "Matching donor area" ? "match" : ""}">${location.kind === "Donation camp" ? "◷" : location.kind === "Hospital" ? "✚" : location.kind === "Matching donor area" ? "♡" : "▦"}</span><span><strong>${escapeHtml(location.name)}</strong><small>${escapeHtml(location.kind)} · ${escapeHtml(location.area)}, ${escapeHtml(location.city)}${distance === null ? "" : ` · ${distance.toFixed(1)} km`}${matchCount}</small></span>${link}</div>`;
  }).join("") || '<div class="empty-state">No verified map locations available.</div>';
  if (!window.L) {
    $("#mapFallback").hidden = false;
    return;
  }
  const mapElement = $("#networkMap");
  if (!state.mapInstance) {
    state.mapInstance = L.map(mapElement, { scrollWheelZoom: false }).setView([20.2961, 85.8245], 11);
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
    }).addTo(state.mapInstance);
  }
  state.mapMarkers.forEach(marker => marker.remove());
  state.mapMarkers = [];
  locations.forEach(location => {
    const lat = Number(location.latitude), lng = Number(location.longitude);
    if (!Number.isFinite(lat) || !Number.isFinite(lng)) return;
    const color = location.kind === "Donation camp" ? "#f5b75e" : location.kind === "Hospital" ? "#fb6479" : location.kind === "Matching donor area" ? "#a78bfa" : "#46d3b3";
    const marker = L.circleMarker([lat, lng], { radius: 8, color, fillColor: color, fillOpacity: .85, weight: 2 }).addTo(state.mapInstance);
    const url = state.mapOrigin
      ? mapDirectionUrl(state.mapOrigin, [lat, lng])
      : `https://www.openstreetmap.org/?mlat=${lat}&mlon=${lng}#map=16/${lat}/${lng}`;
    const matchCount = location.matching_donors ? `<br>${location.matching_donors} eligible area match${location.matching_donors === 1 ? "" : "es"}` : "";
    marker.bindPopup(`<div class="map-popup"><strong>${escapeHtml(location.name)}</strong>${escapeHtml(location.kind)} · ${escapeHtml(location.area)}${matchCount}<br><a target="_blank" rel="noopener noreferrer" href="${url}">${state.mapOrigin ? "Open directions ↗" : "Open map ↗"}</a></div>`);
    state.mapMarkers.push(marker);
  });
  if (state.mapOrigin) {
    state.mapMarkers.push(L.circleMarker(state.mapOrigin, { radius: 7, color: "#84aef9", fillColor: "#84aef9", fillOpacity: .9 }).addTo(state.mapInstance).bindPopup("Your current location"));
  }
  if (locations.length) {
    const coordinates = state.mapMarkers.map(marker => marker.getLatLng());
    state.mapInstance.fitBounds(L.latLngBounds(coordinates).pad(.16), { maxZoom: 13 });
  }
  $("#mapFallback").hidden = true;
}

function haversine(lat1, lng1, lat2, lng2) {
  const radians = value => value * Math.PI / 180;
  const dLat = radians(lat2 - lat1), dLng = radians(lng2 - lng1);
  const a = Math.sin(dLat / 2) ** 2 + Math.cos(radians(lat1)) * Math.cos(radians(lat2)) * Math.sin(dLng / 2) ** 2;
  return 6371 * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

function locateUser() {
  if (!navigator.geolocation) {
    toast("This browser does not support geolocation. Enter your city and area instead.", "error");
    return;
  }
  toast("Waiting for browser location permission…");
  navigator.geolocation.getCurrentPosition(position => {
    state.mapOrigin = [position.coords.latitude, position.coords.longitude];
    renderMapLocations();
    const nearest = [...state.map].filter(item => item.latitude !== null && item.longitude !== null).sort((a, b) =>
      haversine(...state.mapOrigin, Number(a.latitude), Number(a.longitude)) - haversine(...state.mapOrigin, Number(b.latitude), Number(b.longitude))
    )[0];
    if (nearest) {
      const url = mapDirectionUrl(state.mapOrigin, [Number(nearest.latitude), Number(nearest.longitude)]);
      $("#routeInfo").hidden = false;
      $("#routeInfo").innerHTML = `Nearest verified location: <strong>${escapeHtml(nearest.name)}</strong>. <a href="${url}" target="_blank" rel="noopener noreferrer" style="color:#80dfc8">Get route ↗</a>`;
      state.mapInstance?.setView(state.mapOrigin, 12);
    }
    toast("Your location is used only in this browser session.");
  }, error => {
    const reason = error.code === 1 ? "Location access was declined." : error.code === 2 ? "Your location is unavailable." : "Location lookup timed out.";
    toast(`${reason} You can still browse the map and enter a city or area manually.`, "error");
  }, { enableHighAccuracy: false, timeout: 9000, maximumAge: 300000 });
}

function setFormLocation(form, coords) {
  form.elements.latitude.value = coords.latitude;
  form.elements.longitude.value = coords.longitude;
}

function requestLocation(form) {
  if (!navigator.geolocation) {
    toast("Geolocation is not supported. You can enter the city and area manually.");
    return;
  }
  navigator.geolocation.getCurrentPosition(position => {
    setFormLocation(form, position.coords);
    toast("Approximate location added for donor matching.");
  }, () => toast("Location unavailable. Continue with city and area; precise coordinates are optional.", "error"), { timeout: 9000, maximumAge: 300000 });
}

async function loadMap(group = null) {
  try {
    const result = await api(group ? `map&blood_group=${encodeURIComponent(group)}` : "map");
    state.map = result.locations;
    renderMapLocations();
  } catch (error) {
    $("#mapLocations").innerHTML = `<div class="empty-state">${escapeHtml(error.message)}</div>`;
    $("#mapFallback").hidden = false;
  }
}

function bindEvents() {
  bindNavigation();
  $("#authButton").addEventListener("click", () => {
    if (state.user) {
      if (window.confirm("Sign out of BloodConnect?")) logout();
    } else {
      openAuth("login");
    }
  });
  $("#roleSwitcher").addEventListener("change", event => updateRole(event.currentTarget.value));
  $$(".auth-tab").forEach(tab => tab.addEventListener("click", () => setAuthMode(tab.dataset.authMode)));
  $("#signupRole").addEventListener("change", updateDonorSignupFields);
  $("#authForm").addEventListener("submit", handleAuth);
  $("#requestForm").addEventListener("submit", handleRequestSubmit);
  $("#stockAddForm").addEventListener("submit", addStock);
  $("#stockIssueForm").addEventListener("submit", issueStock);
  $("#campCreateForm").addEventListener("submit", createCamp);
  $("#verifyPassForm").addEventListener("submit", verifyPass);
  $("#grantRoleForm").addEventListener("submit", grantRole);
  $("#notificationButton").addEventListener("click", toggleNotifications);
  $("#closeNotifications").addEventListener("click", () => { $("#notificationPopover").hidden = true; });
  $("#notificationList").addEventListener("click", markNotification);
  $("#locateButton").addEventListener("click", locateUser);
  $("#mapMatchButton").addEventListener("click", () => {
    if (!state.user || !["requester", "staff", "admin"].includes(state.user.role)) {
      openAuth("login");
      toast("Sign in as a requester or staff member to view approximate matching areas.", "error");
      return;
    }
    loadMap($("#mapBloodGroup").value);
  });
  $("#signupLocation").addEventListener("click", () => requestLocation($("#authForm")));
  $("#requestLocation").addEventListener("click", () => requestLocation($("#requestForm")));
  document.addEventListener("change", event => {
    if (event.target.id === "availabilityToggle") toggleAvailability(event);
  });
  document.addEventListener("click", event => {
    const response = event.target.closest("[data-respond]");
    if (response) respondToRequest(response);
    const fulfill = event.target.closest("[data-fulfill]");
    if (fulfill) fulfillRequest(fulfill);
    const matches = event.target.closest("[data-matches]");
    if (matches) showMatches(matches);
    const book = event.target.closest("[data-book-camp]");
    if (book) bookCamp(book);
    const donation = event.target.closest("[data-record-donation]");
    if (donation) recordDonation();
    if (event.target === $("#notificationPopover")) $("#notificationPopover").hidden = true;
  });
}

async function boot() {
  setSelectOptions();
  renderCompatibility();
  bindEvents();
  try {
    const result = await api("auth/me");
    state.user = result.user;
  } catch (error) {
    toast(error.message, "error");
  }
  await refreshData();
  await loadMap();
  window.setInterval(() => {
    if (!document.hidden) refreshData();
  }, 20000);
  document.addEventListener("visibilitychange", () => {
    if (!document.hidden) refreshData();
  });
}

boot();
