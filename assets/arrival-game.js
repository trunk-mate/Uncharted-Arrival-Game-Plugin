/* Uncharted Arrival Game JS v0.4.5 */
(function () {

  // === Level Up UI ===
  function showLevelUpDialog(xp, options = {}) {
    const levelAfter   = xp.level_after || xp.level || 1;
    const levelBefore  = xp.level_before || (levelAfter - 1) || 1;
    const streakDays   = xp.streak_days || xp.current_streak_days || 1;

    const onClose = typeof options.onClose === "function" ? options.onClose : null;

    const existing = document.querySelector(".ua-levelup-overlay");
    if (existing) existing.remove();

    const overlay = document.createElement("div");
    overlay.className = "ua-levelup-overlay";

    overlay.innerHTML = `
      <div class="ua-levelup-card">
        <div class="ua-levelup-title">Level Up</div>
        <div class="ua-levelup-main">
          You reached <span>Level ${levelAfter}</span>!
        </div>
        <div class="ua-levelup-sub">
          Your streak is now ${streakDays} day${streakDays === 1 ? "" : "s"} in a row.
        </div>
        <div class="ua-levelup-meta">
          Keep guessing once a day to keep your streak alive and power up your XP multiplier.
        </div>
        <button type="button" class="ua-levelup-button">Got it!</button>
      </div>
    `;

    document.body.appendChild(overlay);

    function closeOverlay() {
      overlay.remove();
      if (onClose) onClose();
    }

    overlay.querySelector(".ua-levelup-button").addEventListener("click", closeOverlay);
    overlay.addEventListener("click", (e) => { if (e.target === overlay) closeOverlay(); });

    const card = overlay.querySelector(".ua-levelup-card");
    spawnLevelUpFireworks(card);
  }

  function spawnLevelUpFireworks(cardElement) {
    const colors = ["ua-firework--pink","ua-firework--blue","ua-firework--purple","ua-firework--lime"];
    const rect = cardElement.getBoundingClientRect();
    const centerX = rect.width / 2;
    const topY = rect.height * 0.25;

    const bursts = 4;
    const perBurst = 10;

    for (let b = 0; b < bursts; b++) {
      setTimeout(() => {
        for (let i = 0; i < perBurst; i++) {
          const fx = document.createElement("div");
          fx.className = "ua-firework " + colors[Math.floor(Math.random() * colors.length)];
          const angle = (Math.PI * 2 * i) / perBurst + Math.random() * 0.5;
          const distance = 60 + Math.random() * 40;
          const offsetX = Math.cos(angle) * distance;
          const offsetY = Math.sin(angle) * distance * 0.7 * -1;

          fx.style.left = `${centerX}px`;
          fx.style.top = `${topY}px`;
          fx.style.setProperty("--fx-x", `${offsetX}px`);
          fx.style.setProperty("--fx-y", `${offsetY}px`);
          fx.style.animationDelay = Math.random() * 0.2 + "s";

          cardElement.appendChild(fx);
          setTimeout(() => fx.remove(), 1200);
        }
      }, b * 220);
    }
  }

  window.UnchartedXP = window.UnchartedXP || {};
  window.UnchartedXP.showLevelUpDialog = showLevelUpDialog;

  // --- Race start & window state ---
  const DEFAULT_RACE_START_ISO = "2026-12-12T18:30:00Z";
  let RACE_START = null;
  let WINDOW_START_DAY = null;
  let WINDOW_END_DAY = null;

  const FASTEST_DAYS = 29;
  const AVERAGE_DAYS = 55;
  const SLOWEST_DAYS = 120;

  let FASTEST_DATE = null;
  let AVERAGE_DATE = null;
  let SLOWEST_DATE = null;

  let RACE_DAY_STR = "";
  let FASTEST_DAY_STR = "";
  let AVERAGE_DAY_STR = "";
  let SLOWEST_DAY_STR = "";

  // backend-driven icon urls
  let STATUS_ICONS = {};

  const MILESTONES = [100, 500, 1000, 5000, 10000];

  function addDays(date, days) {
    const d = new Date(date.getTime());
    d.setUTCDate(d.getUTCDate() + days);
    return d;
  }

  function ymd(date) {
    const y = date.getUTCFullYear();
    const m = String(date.getUTCMonth() + 1).padStart(2, "0");
    const d = String(date.getUTCDate()).padStart(2, "0");
    return `${y}-${m}-${d}`;
  }

  function diffFromRaceStart(target) {
    if (!RACE_START) return { days: 0, hours: 0, minutes: 0 };
    let diffSec = (target.getTime() - RACE_START.getTime()) / 1000;
    if (diffSec < 0) diffSec = 0;
    const totalMinutes = Math.floor(diffSec / 60);
    const days = Math.floor(totalMinutes / (60 * 24));
    const hours = Math.floor((totalMinutes - days * 60 * 24) / 60);
    const minutes = totalMinutes - days * 60 * 24 - hours * 60;
    return { days, hours, minutes };
  }

  function formatAmount(amt) {
    if (amt >= 1000000) return `$${(amt / 1000000).toFixed(1)}M`;
    if (amt >= 1000) {
      if (amt % 1000 === 0) return `$${amt / 1000}k`;
      return `$${(amt / 1000).toFixed(1)}k`;
    }
    return `$${amt}`;
  }

  function loadTakenSlots() {
    const base = window.location.origin;
    return fetch(base + "/wp-json/uncharted/v1/taken-slots?t=" + Date.now(), { cache: "no-store" })
      .then(res => res.json())
      .then(data => { if (data && data.ok && data.taken) takenSlots = data.taken; })
      .catch(err => console.error("Error loading taken slots:", err));
  }

  function initFromRaceStart(raceStartIso) {
    const dt = new Date(raceStartIso);
    RACE_START = isNaN(dt.getTime()) ? new Date(DEFAULT_RACE_START_ISO) : dt;

    WINDOW_START_DAY = new Date(Date.UTC(
      RACE_START.getUTCFullYear(),
      RACE_START.getUTCMonth(),
      RACE_START.getUTCDate(),
      0,0,0
    ));
    WINDOW_END_DAY = addDays(WINDOW_START_DAY, 120);

    FASTEST_DATE = addDays(RACE_START, FASTEST_DAYS);
    AVERAGE_DATE = addDays(RACE_START, AVERAGE_DAYS);
    SLOWEST_DATE = addDays(RACE_START, SLOWEST_DAYS);

    RACE_DAY_STR = ymd(RACE_START);
    FASTEST_DAY_STR = ymd(FASTEST_DATE);
    AVERAGE_DAY_STR = ymd(AVERAGE_DATE);
    SLOWEST_DAY_STR = ymd(SLOWEST_DATE);
  }

  function isWithinWindowDay(date) {
    return WINDOW_START_DAY && WINDOW_END_DAY &&
      date.getTime() >= WINDOW_START_DAY.getTime() &&
      date.getTime() <= WINDOW_END_DAY.getTime();
  }

  // --- DOM refs ---
  const calendarEl = document.getElementById("ag-calendar");
  const monthLabelEl = document.getElementById("ag-month-label");
  const prevMonthBtn = document.getElementById("ag-prev-month");
  const nextMonthBtn = document.getElementById("ag-next-month");

  const timeHeaderEl = document.getElementById("ag-time-header");
  const timeGridEl = document.getElementById("ag-time-grid");
  const summaryEl = document.getElementById("ag-summary");
  const formEl = document.getElementById("ag-form");
  const nameEl = document.getElementById("ag-name");
  const emailEl = document.getElementById("ag-email");
  const remindersEl = document.getElementById("ag-reminders");
  const statusEl = document.getElementById("ag-status");

  const guessModalEl = document.getElementById("ag-guess-modal");
  const donateChoiceModalEl = document.getElementById("ag-donate-choice-modal");
  const donorboxModalEl = document.getElementById("ag-donorbox-modal");

  const modalCloseGuessBtn = document.getElementById("ag-modal-close-guess");
  const modalCloseDonateChoiceBtn = document.getElementById("ag-modal-close-donate-choice");
  const modalCloseDonorboxBtn = document.getElementById("ag-modal-close-donorbox");

  const guessListEl = document.getElementById("ag-latest-list");
  const milestonesEl = document.getElementById("ag-milestones");
  const modalTitleEl = document.getElementById("ag-modal-title");

  const donateMessageEl = document.getElementById("ag-donate-message");
  const donorboxFrameEl = document.getElementById("ag-donorbox-frame");
  const donateBubbles = document.querySelectorAll(".ag-donate-bubble");

  // --- State ---
  let selectedDate = null;
  let selectedDateTime = null;
  let currentMonthStart = null;
  let takenSlots = {};

  const overlayEl = document.getElementById("ag-modal-overlay");

  function showModal(modalEl) {
    overlayEl.style.display = "flex";
    guessModalEl.style.display = "none";
    donateChoiceModalEl.style.display = "none";
    donorboxModalEl.style.display = "none";
    modalEl.style.display = "block";
  }

  function hideModal(modalEl) {
    modalEl.style.display = "none";
    if (
      guessModalEl.style.display === "none" &&
      donateChoiceModalEl.style.display === "none" &&
      donorboxModalEl.style.display === "none"
    ) {
      overlayEl.style.display = "none";
    }
  }

  modalCloseGuessBtn.addEventListener("click", () => hideModal(guessModalEl));
  modalCloseDonateChoiceBtn.addEventListener("click", () => hideModal(donateChoiceModalEl));
  modalCloseDonorboxBtn.addEventListener("click", () => hideModal(donorboxModalEl));

  overlayEl.addEventListener("click", (e) => {
    if (e.target === overlayEl) {
      hideModal(guessModalEl);
      hideModal(donateChoiceModalEl);
      hideModal(donorboxModalEl);
    }
  });

  document.addEventListener("keydown", (e) => {
    if (e.key === "Escape") {
      hideModal(guessModalEl);
      hideModal(donateChoiceModalEl);
      hideModal(donorboxModalEl);
    }
  });

  function openGuessModal() { showModal(guessModalEl); }

  function showDonateChoiceModal(message) {
    donateMessageEl.textContent = message;
    hideModal(guessModalEl);
    showModal(donateChoiceModalEl);
  }

  function loadLocalHints() {
    try {
      const raw = localStorage.getItem("atl_user_hints");
      if (!raw) return null;
      const hints = JSON.parse(raw);
      if (hints.email && emailEl && emailEl.value === "") emailEl.value = hints.email;
      if (hints.last_display_name && nameEl && nameEl.value === "") nameEl.value = hints.last_display_name;
      return hints;
    } catch (e) {
      console.warn("Error loading local hints", e);
      return null;
    }
  }

  const DONORBOX_BASE = "https://donorbox.org/embed/team-uncharted-rowing-3000-miles-across-the-atlantic-2";
  donateBubbles.forEach((btn) => {
    btn.addEventListener("click", () => {
      const amt = btn.getAttribute("data-amt") || "5";
      donorboxFrameEl.src = `${DONORBOX_BASE}?amount=${encodeURIComponent(amt)}`;
      hideModal(donateChoiceModalEl);
      showModal(donorboxModalEl);
    });
  });

  // --- Calendar ---
  function clearSelectedDay() {
    const prev = calendarEl.querySelector(".ag-day--selected");
    if (prev) prev.classList.remove("ag-day--selected");
  }

  function onDateSelected(date, cellEl) {
    clearSelectedDay();
    cellEl.classList.add("ag-day--selected");
    selectedDate = date;
    selectedDateTime = null;
    buildTimeSlots(date);
    updateSummary();

    if (modalTitleEl && WINDOW_START_DAY) {
      const dayMidnight = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate(), 0,0,0));
      const msPerDay = 24*60*60*1000;
      const dayIndex = Math.floor((dayMidnight.getTime() - WINDOW_START_DAY.getTime()) / msPerDay);
      modalTitleEl.textContent = dayIndex === 0
        ? "Race day (0 days from race start)"
        : `${dayIndex} day${dayIndex === 1 ? "" : "s"} from race start`;
    }

    formEl.style.display = "block";
    openGuessModal();
  }

  function buildCalendar() {
    if (!calendarEl || !RACE_START) return;
    calendarEl.innerHTML = "";

    if (!currentMonthStart) {
      currentMonthStart = new Date(Date.UTC(RACE_START.getUTCFullYear(), RACE_START.getUTCMonth(), 1, 0,0,0));
    }

    const year = currentMonthStart.getUTCFullYear();
    const month = currentMonthStart.getUTCMonth();

    const monthName = currentMonthStart.toLocaleString("en-US", { month: "long", timeZone: "UTC" });
    monthLabelEl.textContent = `${monthName} ${year}`;

    const prevMonth = new Date(Date.UTC(year, month - 1, 1, 0,0,0));
    const nextMonth = new Date(Date.UTC(year, month + 1, 1, 0,0,0));

    const minMonth = new Date(Date.UTC(WINDOW_START_DAY.getUTCFullYear(), WINDOW_START_DAY.getUTCMonth(), 1, 0,0,0));
    const maxMonth = new Date(Date.UTC(WINDOW_END_DAY.getUTCFullYear(), WINDOW_END_DAY.getUTCMonth(), 1, 0,0,0));

    prevMonthBtn.classList.toggle("ag-month-btn--disabled", prevMonth.getTime() < minMonth.getTime());
    nextMonthBtn.classList.toggle("ag-month-btn--disabled", nextMonth.getTime() > maxMonth.getTime());

    const grid = document.createElement("div");
    grid.className = "ag-month-grid";

    const daysInMonth = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();

    for (let day = 1; day <= daysInMonth; day++) {
      const dayDate = new Date(Date.UTC(year, month, day, 0,0,0));
      const dayStr = ymd(dayDate);

      const cell = document.createElement("button");
      cell.type = "button";
      cell.className = "ag-day";
      cell.dataset.date = dayDate.toISOString();

      const num = document.createElement("div");
      num.className = "ag-day-number";
      num.textContent = day;
      cell.appendChild(num);

      let labelText = "";
      let labelClass = "ag-day-label";

      if (dayStr === RACE_DAY_STR) { labelText = "Race Start"; labelClass += " ag-day-label--race"; }
      else if (dayStr === FASTEST_DAY_STR) { labelText = "Fastest Finish"; }
      else if (dayStr === AVERAGE_DAY_STR) { labelText = "Average Finish"; }
      else if (dayStr === SLOWEST_DAY_STR) { labelText = "Slowest Finish"; }

      if (!isWithinWindowDay(dayDate)) cell.classList.add("ag-day--disabled");

      if (labelText) {
        const label = document.createElement("div");
        label.className = labelClass;
        label.textContent = labelText;
        cell.appendChild(label);
      }

      cell.addEventListener("click", function () {
        if (cell.classList.contains("ag-day--disabled")) return;
        onDateSelected(dayDate, cell);
      });

      grid.appendChild(cell);
    }

    calendarEl.appendChild(grid);
  }

  // --- Time slots ---
  function clearSelectedTime() {
    const prev = timeGridEl.querySelector(".ag-time-slot--selected");
    if (prev) prev.classList.remove("ag-time-slot--selected");
  }

  function onTimeSelected(date, hour, minute, btn) {
    clearSelectedTime();
    btn.classList.add("ag-time-slot--selected");
    selectedDateTime = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate(), hour, minute, 0));
    updateSummary();
  }

  function buildTimeSlots(date) {
    timeGridEl.innerHTML = "";
    timeHeaderEl.style.display = "block";

    const dateStr = date.toLocaleString("en-US", { month:"short", day:"numeric", year:"numeric", timeZone:"UTC" });
    timeHeaderEl.textContent = `Choose a time on ${dateStr} (UTC, 10-minute intervals)`;

    const isRaceDay = ymd(date) === RACE_DAY_STR;

    const dayKey = ymd(date);
    const takenTimes = takenSlots[dayKey] || [];

    for (let hour = 0; hour < 24; hour++) {
      for (let minute = 0; minute < 60; minute += 10) {
        const hh = String(hour).padStart(2, "0");
        const mm = String(minute).padStart(2, "0");
        const tKey = `${hh}:${mm}`;

        const slotBtn = document.createElement("button");
        slotBtn.type = "button";
        slotBtn.className = "ag-time-slot";
        slotBtn.textContent = `${tKey} UTC`;

        if (isRaceDay) {
          if (hour < RACE_START.getUTCHours() ||
              (hour === RACE_START.getUTCHours() && minute < RACE_START.getUTCMinutes())) {
            slotBtn.classList.add("ag-time-slot--disabled");
          }
        }

        if (takenTimes.includes(tKey)) {
          slotBtn.classList.add("ag-time-slot--disabled");
          slotBtn.style.opacity = ".3";
        } else {
          slotBtn.addEventListener("click", function () {
            if (slotBtn.classList.contains("ag-time-slot--disabled")) return;
            onTimeSelected(date, hour, minute, slotBtn);
          });
        }

        timeGridEl.appendChild(slotBtn);
      }
    }
  }

  function updateSummary() {
    if (!selectedDateTime) {
      summaryEl.style.display = "none";
      summaryEl.textContent = "";
      return;
    }
    const dateStr = selectedDateTime.toLocaleString("en-US", {
      month:"short", day:"numeric", year:"numeric",
      hour:"2-digit", minute:"2-digit", hour12:false, timeZone:"UTC"
    });
    const diff = diffFromRaceStart(selectedDateTime);
    summaryEl.textContent = `You’re guessing we arrive on ${dateStr} UTC — ${diff.days} days, ${diff.hours} hours, ${diff.minutes} minutes after race start.`;
    summaryEl.style.display = "block";
  }

  // --- Icon mapping for guesses (now URL-based) ---
  function getIconUrlForGuess(g) {
    if (!g || !g.title) return "";
    const status = String(g.title).toLowerCase().trim();
    if (STATUS_ICONS && STATUS_ICONS[status]) return STATUS_ICONS[status];

    // ultra-safe fallback: if you typed "ambassador"/"hero"/"legend"/"crew" but icons didn't load
    const fallback = {
      ambassador: "https://uncharted-life.com/wp-content/uploads/2025/12/Ambassador-Logo.png",
      hero:       "https://uncharted-life.com/wp-content/uploads/2025/12/Hero-Logo.png",
      legend:     "https://uncharted-life.com/wp-content/uploads/2025/12/Legend-Logo.png",
      crew:       "https://uncharted-life.com/wp-content/uploads/2025/12/Crew-Logo.png",
    };
    return fallback[status] || "";
  }

  function renderMilestones(totalRaised) {
    if (!milestonesEl) return;
    milestonesEl.innerHTML = "";

    MILESTONES.forEach(function (amount) {
      const node = document.createElement("div");
      node.className = "ag-milestone";
      if (totalRaised >= amount) node.classList.add("ag-milestone--reached");

      const dot = document.createElement("span");
      dot.className = "ag-m-dot";

      const label = document.createElement("span");
      label.className = "ag-m-label";
      label.textContent = formatAmount(amount);

      node.appendChild(dot);
      node.appendChild(label);
      milestonesEl.appendChild(node);
    });
  }

  // --- Load state: guesses + total_raised + race_start + status_icons ---
  function loadStateAndRender() {
    const base = window.location.origin;

    fetch(base + "/wp-json/uncharted/v1/state?limit=50&t=" + Date.now(), { cache: "no-store" })
      .then(r => r.json())
      .then(data => {
        if (!data || !data.ok) return;

        if (data.status_icons && typeof data.status_icons === "object") {
          STATUS_ICONS = data.status_icons;
        }

        if (data.race_start) {
          initFromRaceStart(data.race_start);
          currentMonthStart = null;
          buildCalendar();
        }

        guessListEl.innerHTML = "";

        (data.guesses || []).forEach(g => {
          const li = document.createElement("li");

          const left = document.createElement("span");
          left.className = "ag-guess-left";

          const iconUrl = getIconUrlForGuess(g);
          if (iconUrl) {
            const iconSpan = document.createElement("span");
            iconSpan.className = "ag-guess-icon";
            iconSpan.style.backgroundImage = `url("${iconUrl}")`;
            left.appendChild(iconSpan);
          }

          const nameSpan = document.createElement("span");
          nameSpan.className = "ag-guess-name";
          nameSpan.textContent = g.name;
          left.appendChild(nameSpan);

          const diffSpan = document.createElement("span");
          diffSpan.className = "ag-guess-diff";
          diffSpan.textContent = g.diff_text;

          li.appendChild(left);
          li.appendChild(diffSpan);
          guessListEl.appendChild(li);
        });

        const totalRaised = typeof data.total_raised === "number" ? data.total_raised : 0;
        renderMilestones(totalRaised);
      })
      .catch(err => console.error("Arrival game state error", err));
  }

  // --- Submit guess ---
  formEl.addEventListener("submit", function (e) {
    e.preventDefault();
    statusEl.textContent = "";
    statusEl.className = "ag-status";

    if (!selectedDateTime) {
      statusEl.textContent = "Please choose a date and time first.";
      statusEl.classList.add("ag-status--error");
      return;
    }

    const name = nameEl.value.trim();
    const email = emailEl.value.trim();

    if (!name || !email) {
      statusEl.textContent = "Please enter your name and email.";
      statusEl.classList.add("ag-status--error");
      return;
    }

    const payload = {
      name,
      email,
      guessed_at: selectedDateTime.toISOString(),
      reminders_opt_in: !!remindersEl.checked,
    };

    const base = window.location.origin;

    fetch(base + "/wp-json/uncharted/v1/guess", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload),
    })
      .then(r => {
        if (!r.ok) throw new Error("HTTP " + r.status);
        return r.json();
      })
      .then(data => {
        if (!data || !data.ok) {
          let msg = "Something went wrong. Please try again.";
          switch (data && data.reason) {
            case "already_guessed_today": msg = "You’ve already made your free guess today. Come back tomorrow!"; break;
            case "ip_cap_reached": msg = "Too many guesses from this connection today. Please try again tomorrow."; break;
            case "invalid_input": msg = "Please check your name, email, and time — then try again."; break;
            case "slot_taken": msg = "That arrival time was just claimed by another player — please pick a different one."; break;
            case "invalid_date": msg = "That doesn’t look like a valid time. Please choose again."; break;
          }
          statusEl.textContent = msg;
          statusEl.classList.add("ag-status--error");
          return;
        }

        // XP overlay only if leveled up
        if (data.xp &&
            typeof data.xp.level !== "undefined" &&
            typeof data.xp.level_before !== "undefined" &&
            data.xp.level > data.xp.level_before) {
          try { showLevelUpDialog(data.xp); } catch (e) { console.warn("XP dialog failed", e); }
        }

        // Mark taken locally
        if (selectedDateTime && selectedDate) {
          const dayKey = ymd(selectedDateTime);
          const hh = String(selectedDateTime.getUTCHours()).padStart(2, "0");
          const mm = String(selectedDateTime.getUTCMinutes()).padStart(2, "0");
          const tKey = `${hh}:${mm}`;
          if (!takenSlots[dayKey]) takenSlots[dayKey] = [];
          if (!takenSlots[dayKey].includes(tKey)) takenSlots[dayKey].push(tKey);
          buildTimeSlots(selectedDate);
        }

        const diff = diffFromRaceStart(selectedDateTime);
        const diffText = `${diff.days} days, ${diff.hours} hours, ${diff.minutes} minutes`;
        const msg = `You’re in! We’ve logged your guess of ${diffText}. Every oar stroke is powered by supporters like you — would you chip in to help fund the row?`;

        try {
          const hints = { email, last_display_name: name };
          localStorage.setItem("atl_user_hints", JSON.stringify(hints));
        } catch (e) {}

        formEl.reset();
        statusEl.textContent = "";
        statusEl.className = "ag-status";

        loadStateAndRender();
        showDonateChoiceModal(msg);
      })
      .catch(err => {
        console.error("Guess submit error", err);
        statusEl.textContent = "Network error. Please try again.";
        statusEl.classList.add("ag-status--error");
      });
  });

  // --- Month navigation ---
  prevMonthBtn.addEventListener("click", function () {
    if (prevMonthBtn.classList.contains("ag-month-btn--disabled")) return;
    currentMonthStart = new Date(Date.UTC(
      currentMonthStart.getUTCFullYear(),
      currentMonthStart.getUTCMonth() - 1,
      1,0,0,0
    ));
    buildCalendar();
  });

  nextMonthBtn.addEventListener("click", function () {
    if (nextMonthBtn.classList.contains("ag-month-btn--disabled")) return;
    currentMonthStart = new Date(Date.UTC(
      currentMonthStart.getUTCFullYear(),
      currentMonthStart.getUTCMonth() + 1,
      1,0,0,0
    ));
    buildCalendar();
  });

  // --- INIT ---
  initFromRaceStart(DEFAULT_RACE_START_ISO);
  loadLocalHints();

  loadTakenSlots().then(function () {
    currentMonthStart = new Date(Date.UTC(RACE_START.getUTCFullYear(), RACE_START.getUTCMonth(), 1,0,0,0));
    buildCalendar();
    loadStateAndRender();
  });

})();