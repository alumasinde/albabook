/*
 * Public booking page wizard (data-page="booking", book.* host).
 * Steps: service → date & time → details → confirm.
 *
 * Picking a time reserves it (a short "hold") so nobody else can take it
 * while the customer types their details; the hold is kept alive while the
 * page is open and released when they change their mind or leave. The
 * booking write stays server-authoritative: availability is re-checked
 * inside the transaction, and conflicts come back with nearby times the
 * customer can take in one tap.
 */
(function () {
  'use strict';

  const AlbaBook = window.AlbaBook;
  const ui = AlbaBook.ui;
  const el = ui.el;

  /* Extend the hold when this little time is left (seconds). */
  const EXTEND_WHEN_LEFT = 75;
  /* Start warning the customer when this little time is left (seconds). */
  const WARN_WHEN_LEFT = 60;

  function randomId(prefix) {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return prefix + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
  }

  /* One id per browser tab: lets the server tell customers behind the same
     mobile-network IP apart when it limits holds per customer. */
  function tabClientId() {
    try {
      let id = sessionStorage.getItem('albabook_booking_client');
      if (!id) {
        id = randomId('c-');
        sessionStorage.setItem('albabook_booking_client', id);
      }
      return id;
    } catch (e) {
      return randomId('c-');
    }
  }

  function formatDay(iso) {
    try {
      return new Date(iso + 'T00:00:00').toLocaleDateString(document.documentElement.lang || 'en', {
        weekday: 'short', day: 'numeric', month: 'short',
      });
    } catch (e) {
      return iso;
    }
  }

  function clock(seconds) {
    const s = Math.max(0, Math.floor(seconds));
    return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
  }

  /* Conflict details ride in error.fields next to real field errors. */
  function conflictDetails(error) {
    const fields = Object.assign({}, (error && error.fields) || {});
    const alternatives = Array.isArray(fields.alternatives) ? fields.alternatives : [];
    const nextAvailable = typeof fields.next_available === 'string' ? fields.next_available : null;
    delete fields.alternatives;
    delete fields.next_available;
    delete fields.time;
    return { alternatives, nextAvailable, fields };
  }

  AlbaBook.pages.register('booking', function (root) {
    const slug = root.getAttribute('data-slug');
    const base = root.getAttribute('data-api-base') || '/' + encodeURIComponent(slug || '');
    const clientId = tabClientId();

    const state = {
      service: null, branch: '', staff: '', date: '', slot: null,
      idempotencyKey: null,
      hold: null, // { token, expiresAt (ms), slotKey, extendable }
    };
    const steps = ['service', 'datetime', 'details', 'confirm'];
    let step = 0;

    const panels = {
      service: root.querySelector('[data-step="service"]'),
      datetime: root.querySelector('[data-step="datetime"]'),
      details: root.querySelector('[data-step="details"]'),
      confirm: root.querySelector('[data-step="confirm"]'),
      success: root.querySelector('[data-step="success"]'),
    };
    const dots = Array.from(root.querySelectorAll('[data-step-dot]'));

    function showStep(index) {
      step = index;
      placeHoldBanner();
      const name = steps[index] || 'success';
      Object.entries(panels).forEach(([key, panel]) => {
        if (panel) panel.hidden = key !== name;
      });
      dots.forEach((dot, i) => {
        dot.classList.toggle('is-active', i === index);
        dot.classList.toggle('is-done', i < index);
      });
      const first = panels[name];
      if (first) {
        const focusable = first.querySelector('button:not([disabled]), input, select');
        if (focusable) focusable.focus({ preventScroll: true });
        first.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      }
    }

    function slotKey(slot) {
      return slot ? state.date + ' ' + slot.start_time + ' ' + slot.staff_id : '';
    }

    /* ------------------------------------------------------------ holds */
    let holdTimer = null;
    let extending = false;
    const holdBanner = el('div', 'hold-banner');
    holdBanner.setAttribute('role', 'status');
    holdBanner.setAttribute('aria-live', 'polite');
    holdBanner.hidden = true;

    /* The banner sits above "Continue" on the time step and under the
       summary on the details step. */
    function placeHoldBanner() {
      if (step === 1) {
        const btn = root.querySelector('[data-to-details]');
        if (btn) btn.insertAdjacentElement('beforebegin', holdBanner);
      } else if (step === 2) {
        const review = root.querySelector('[data-review]');
        if (review) review.insertAdjacentElement('afterend', holdBanner);
      }
    }

    function stopHoldTimer() {
      if (holdTimer) window.clearInterval(holdTimer);
      holdTimer = null;
    }

    function releaseHold(options) {
      const hold = state.hold;
      state.hold = null;
      stopHoldTimer();
      renderHoldBanner();
      if (!hold) return;
      const body = { hold_token: hold.token };
      if (options && options.keepalive) {
        // Page is going away: fire-and-forget that survives unload.
        try {
          fetch(base + '/hold/release', {
            method: 'POST',
            keepalive: true,
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              Accept: 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-Token': AlbaBook.csrfToken(),
            },
            body: JSON.stringify(body),
          });
        } catch (e) { /* best effort; holds expire on their own */ }
        return;
      }
      AlbaBook.api.post(base + '/hold/release', body).catch(() => {});
    }

    function startHold(token, expiresIn, slot) {
      state.hold = {
        token,
        expiresAt: Date.now() + Math.max(0, Number(expiresIn) || 0) * 1000,
        slotKey: slotKey(slot),
        extendable: true,
      };
      stopHoldTimer();
      holdTimer = window.setInterval(tickHold, 1000);
      tickHold();
    }

    function secondsLeft() {
      return state.hold ? (state.hold.expiresAt - Date.now()) / 1000 : 0;
    }

    function tickHold() {
      if (!state.hold) return;
      const left = secondsLeft();
      if (left <= 0) {
        // Expired: the time may still be free; booking will try to re-hold.
        state.hold = null;
        stopHoldTimer();
      } else if (left <= EXTEND_WHEN_LEFT && state.hold.extendable && !extending && step >= 1) {
        extendHold();
      }
      renderHoldBanner();
    }

    function extendHold() {
      const hold = state.hold;
      if (!hold) return;
      extending = true;
      AlbaBook.api
        .post(base + '/hold/extend', { hold_token: hold.token })
        .then((result) => {
          if (state.hold !== hold) return;
          hold.expiresAt = Date.now() + Math.max(0, Number(result.expires_in) || 0) * 1000;
          hold.extendable = !!result.extended;
        })
        .catch((error) => {
          if (state.hold !== hold) return;
          if (error && error.code === 'HOLD_EXPIRED') {
            state.hold = null;
            stopHoldTimer();
          } else {
            hold.extendable = false; // network trouble: stop retrying, keep counting down
          }
        })
        .finally(() => {
          extending = false;
          renderHoldBanner();
        });
    }

    function renderHoldBanner() {
      if (!state.slot || step < 1 || step > 2) {
        holdBanner.hidden = true;
        return;
      }
      holdBanner.hidden = false;
      holdBanner.classList.remove('is-warning', 'is-muted');
      const icon = el('i', 'fa-solid fa-lock');
      icon.setAttribute('aria-hidden', 'true');
      if (state.hold) {
        const left = secondsLeft();
        const text = state.hold.extendable || left > WARN_WHEN_LEFT
          ? 'We’re holding ' + state.slot.start_time + ' for you'
          : 'Your hold on ' + state.slot.start_time + ' ends in ' + clock(left) + ' — finish booking to keep it';
        if (!state.hold.extendable && left <= WARN_WHEN_LEFT) holdBanner.classList.add('is-warning');
        holdBanner.replaceChildren(icon, el('span', '', text));
      } else {
        holdBanner.classList.add('is-muted');
        icon.className = 'fa-regular fa-clock';
        holdBanner.replaceChildren(icon, el('span', '', state.slot.start_time + ' isn’t held yet — we’ll check it’s still free when you book'));
      }
    }

    /**
     * Reserve the chosen time. Resolves true when held; false when the time
     * is gone (alternatives are then on screen). Other failures resolve
     * true so the customer can still try to book — the server re-checks.
     */
    function holdSlot(slot) {
      const previous = state.hold;
      state.hold = null;
      stopHoldTimer();
      return AlbaBook.api
        .post(base + '/hold', {
          service: state.service.id,
          branch: state.branch || undefined,
          staff: slot.staff_id,
          date: state.date,
          time: slot.start_time,
          client_id: clientId,
          replace: previous ? previous.token : undefined,
        })
        .then((result) => {
          if (state.slot !== slot) {
            // The customer picked something else while this was in flight.
            AlbaBook.api.post(base + '/hold/release', { hold_token: result.hold_token }).catch(() => {});
            return false;
          }
          startHold(result.hold_token, result.expires_in, slot);
          return true;
        })
        .catch((error) => {
          if (error && ['SLOT_UNAVAILABLE', 'STAFF_UNAVAILABLE', 'RESOURCE_UNAVAILABLE'].includes(error.code)) {
            const details = conflictDetails(error);
            showAlternatives(error.message || 'That time was just taken.', details.alternatives, details.nextAvailable);
            return false;
          }
          renderHoldBanner();
          return true;
        });
    }

    /* --------------------------------------------------- service step */
    function loadStaff() {
      if (!staffSel || !state.service) return;
      AlbaBook.api
        .get(base + '/staff', { query: { service: state.service.id, branch: state.branch } })
        .then((result) => {
          const staff = result.staff || [];
          const current = state.staff;
          staffSel.replaceChildren(el('option', '', staffSel.getAttribute('data-empty-label') || 'Any available staff'));
          staffSel.firstChild.value = '';
          staff.forEach((member) => {
            const option = el('option', '', member.name);
            option.value = member.id;
            staffSel.append(option);
          });
          // Keep the choice if that person also does the new service.
          staffSel.value = staff.some((m) => String(m.id) === String(current)) ? current : '';
          state.staff = staffSel.value;
        })
        .catch(() => {});
    }

    root.querySelectorAll('[data-service-card]').forEach((card) => {
      card.addEventListener('click', () => {
        const changed = !state.service || state.service.id !== card.getAttribute('data-service-id');
        state.service = {
          id: card.getAttribute('data-service-id'),
          name: card.getAttribute('data-service-name'),
          price: card.getAttribute('data-service-price'),
          duration: card.getAttribute('data-service-duration'),
        };
        root.querySelectorAll('[data-service-card]').forEach((c) => c.classList.toggle('is-selected', c === card));
        root.querySelectorAll('[data-selected-service]').forEach((selected) => {
          selected.replaceChildren(
            el('span', 'block text-sm font-semibold text-ink', state.service.name),
            el('span', 'block text-xs text-muted', state.service.price + ' · ' + state.service.duration + ' min'),
          );
        });
        if (changed) {
          loadStaff();
          clearSlot();
        }
        showStep(1);
        loadSlots();
      });
    });

    /* ------------------------------------------------- datetime step */
    const dateInput = root.querySelector('[data-booking-date]');
    const branchSel = root.querySelector('[data-booking-branch]');
    const staffSel = root.querySelector('[data-booking-staff]');
    const slotsHost = root.querySelector('[data-slot-list]');
    const continueBtn = root.querySelector('[data-to-details]');
    const backToService = root.querySelector('[data-back="service"]');
    let slotsRequest = null;

    function clearSlot() {
      if (state.hold) releaseHold();
      state.slot = null;
      state.idempotencyKey = null;
      if (continueBtn) continueBtn.disabled = true;
      renderHoldBanner();
    }

    function nextAvailableButton(date) {
      const btn = el('button', 'btn btn-secondary btn-sm mt-3', 'Next available: ' + formatDay(date));
      btn.type = 'button';
      btn.addEventListener('click', () => goToDate(date));
      return btn;
    }

    function goToDate(date) {
      state.date = date;
      if (dateInput) dateInput.value = date;
      loadSlots();
    }

    function chip(slot, list) {
      const btn = el('button', 'slot-chip', slot.start_time);
      btn.type = 'button';
      btn.setAttribute('aria-pressed', 'false');
      if (!state.staff && slot.staff_name) btn.title = 'With ' + slot.staff_name;
      btn.addEventListener('click', () => selectSlot(slot, btn, list));
      return btn;
    }

    function selectSlot(slot, btn, list) {
      list.querySelectorAll('.slot-chip').forEach((b) => {
        b.classList.remove('is-selected', 'is-holding');
        b.setAttribute('aria-pressed', 'false');
      });
      btn.classList.add('is-selected', 'is-holding');
      btn.setAttribute('aria-pressed', 'true');
      if (slotKey(slot) !== slotKey(state.slot)) state.idempotencyKey = null;
      state.slot = slot;
      if (continueBtn) continueBtn.disabled = true;
      holdSlot(slot).then((ok) => {
        btn.classList.remove('is-holding');
        if (state.slot !== slot) return;
        if (ok) {
          if (continueBtn) continueBtn.disabled = false;
          renderHoldBanner();
        }
      });
    }

    function renderSlots(slots, message) {
      const list = el('div', 'slot-list');
      slots.forEach((slot) => list.append(chip(slot, list)));
      const nodes = [];
      if (message) nodes.push(el('p', 'slot-hint', message));
      nodes.push(list);
      slotsHost.replaceChildren(...nodes);
      return list;
    }

    /* Conflict: the time went. Offer the closest times on the same day. */
    function showAlternatives(message, alternatives, nextAvailable) {
      state.slot = null;
      state.hold = null;
      stopHoldTimer();
      if (continueBtn) continueBtn.disabled = true;
      if (step !== 1) showStep(1);
      if (!slotsHost) return;
      if (alternatives.length) {
        renderSlots(alternatives, (message || 'That time was just taken.') + ' These are close by:');
        const more = el('button', 'btn btn-ghost btn-sm mt-2', 'See all times');
        more.type = 'button';
        more.addEventListener('click', loadSlots);
        slotsHost.append(more);
      } else {
        const nodes = [el('p', 'slot-hint', (message || 'That time was just taken.') + ' Nothing else is free that day.')];
        if (nextAvailable) nodes.push(nextAvailableButton(nextAvailable));
        slotsHost.replaceChildren(...nodes);
      }
      renderHoldBanner();
    }

    function loadSlots() {
      if (!slotsHost) return;
      clearSlot();
      if (!state.date || !state.service) {
        slotsHost.replaceChildren(el('p', 'text-sm text-muted', 'Choose a date to see available times.'));
        return;
      }
      // Only the latest request may paint: quick date changes must not let
      // an older, slower answer overwrite a newer one.
      if (slotsRequest) slotsRequest.abort();
      const controller = new AbortController();
      slotsRequest = controller;
      slotsHost.replaceChildren(ui.spinner('Finding available times…'));
      AlbaBook.api
        .get(base + '/availability', {
          query: { service: state.service.id, branch: state.branch, staff: state.staff, date: state.date },
          signal: controller.signal,
        })
        .then((result) => {
          if (slotsRequest !== controller) return;
          const slots = result.slots || [];
          if (!slots.length) {
            const empty = ui.emptyState({
              title: 'No times on ' + formatDay(state.date),
              message: result.next_available
                ? 'The next open day is ' + formatDay(result.next_available) + '.'
                : 'Try another date' + (staffSel ? ' or a different staff member.' : '.'),
              icon: 'fa-calendar-xmark',
              actionLabel: result.next_available ? 'Show ' + formatDay(result.next_available) : null,
              onAction: result.next_available ? () => goToDate(result.next_available) : null,
            });
            slotsHost.replaceChildren(empty);
            return;
          }
          renderSlots(slots, null);
        })
        .catch((error) => {
          if (error && error.name === 'AbortError') return;
          if (slotsRequest !== controller) return;
          slotsHost.replaceChildren(ui.errorState(error.message, loadSlots));
        });
    }

    if (dateInput) {
      dateInput.addEventListener('change', () => {
        state.date = dateInput.value;
        loadSlots();
      });
      // The template pre-fills today: show its times without a click.
      state.date = dateInput.value || '';
    }
    if (branchSel) {
      state.branch = branchSel.value;
      branchSel.addEventListener('change', () => {
        state.branch = branchSel.value;
        loadStaff();
        loadSlots();
      });
    }
    if (staffSel) {
      staffSel.addEventListener('change', () => {
        state.staff = staffSel.value;
        loadSlots();
      });
    }
    if (continueBtn) {
      continueBtn.addEventListener('click', () => {
        if (!state.slot) return;
        renderDetails();
        showStep(2);
        renderHoldBanner();
      });
    }
    if (backToService) {
      backToService.addEventListener('click', () => {
        clearSlot();
        showStep(0);
      });
    }

    /* --------------------------------------------------- details step */
    const form = root.querySelector('[data-booking-form]');
    const backToTime = root.querySelector('[data-back="datetime"]');
    const reviewHost = root.querySelector('[data-review]');

    function renderDetails() {
      if (!reviewHost) return;
      const rows = [
        ['Service', state.service.name],
        ['When', formatDay(state.date) + ' · ' + state.slot.start_time],
        ['Staff', state.slot.staff_name || 'First available'],
        ['Price', state.service.price],
      ];
      reviewHost.replaceChildren(
        ...rows.map(([k, v]) => {
          const row = el('div', 'flex items-center justify-between gap-4 py-1.5 text-sm');
          row.append(el('span', 'text-muted', k));
          row.append(el('span', 'font-medium text-ink', v || '—'));
          return row;
        }),
      );
    }
    if (backToTime) {
      backToTime.addEventListener('click', () => {
        // Keep the hold: going back to look is not changing the time.
        showStep(1);
        renderHoldBanner();
      });
    }

    /* Phone verification (business setting): text a code, check it, then
       book with the signed token. Changing the number starts over. */
    const verifyPhone = root.dataset.verifyPhone === '1';
    const otpBox = form ? form.querySelector('[data-otp]') : null;
    const phoneInput = form ? form.querySelector('[name="phone"]') : null;
    const verification = { phone: null, token: null };
    function resetVerification() {
      verification.phone = null;
      verification.token = null;
      if (otpBox) {
        otpBox.hidden = true;
        const code = otpBox.querySelector('[name="code"]');
        if (code) code.value = '';
      }
    }
    if (phoneInput) phoneInput.addEventListener('input', resetVerification);
    function sendCode(phone) {
      return AlbaBook.api.post(base + '/verify-phone', { phone, branch: state.branch || undefined }).then(() => {
        if (!otpBox) return;
        otpBox.hidden = false;
        const sent = otpBox.querySelector('[data-otp-sent]');
        if (sent) sent.textContent = 'Code sent to ' + phone + '. It expires in 10 minutes.';
        const code = otpBox.querySelector('[name="code"]');
        if (code) code.focus();
      });
    }
    if (otpBox) {
      const resend = otpBox.querySelector('[data-otp-resend]');
      if (resend) resend.addEventListener('click', () => {
        const phone = phoneInput ? phoneInput.value.trim() : '';
        ui.setBusy(resend, true, 'Sending…');
        sendCode(phone)
          .then(() => AlbaBook.toast('New code sent.'))
          .catch((error) => AlbaBook.toast(error.message || 'Could not send a code.', 'danger'))
          .finally(() => ui.setBusy(resend, false));
      });
    }

    function bookingPayload(fields) {
      return {
        idempotency_key: state.idempotencyKey,
        service: state.service.id,
        branch: state.branch || undefined,
        staff: state.slot && state.slot.staff_id ? state.slot.staff_id : state.staff || undefined,
        date: state.date,
        time: state.slot.start_time,
        name: fields.name,
        phone: fields.phone,
        email: fields.email || undefined,
        notes: fields.notes || undefined,
        verification_token: verification.token || undefined,
        hold_token: state.hold ? state.hold.token : undefined,
        locale: document.documentElement.lang || 'en',
        source: root.dataset.embed === '1' ? 'widget' : 'public_page',
      };
    }

    let submitting = false;

    if (form) {
      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (submitting || !state.slot) return;
        ui.clearFieldErrors(form);
        const submit = form.querySelector('[type="submit"]');
        submitting = true;
        ui.setBusy(submit, true, 'Booking…');

        const fields = {};
        new FormData(form).forEach((v, k) => { fields[k] = v; });

        const done = () => {
          submitting = false;
          ui.setBusy(submit, false);
        };

        if (verifyPhone) {
          const phone = String(fields.phone || '').trim();
          try {
            if (!(verification.token && verification.phone === phone)) {
              if (!otpBox || otpBox.hidden) {
                // Step 1: text the code, then wait for the customer to type it.
                await sendCode(phone);
                done();
                return;
              }
              // Step 2: check the code and keep the signed token.
              const checked = await AlbaBook.api.post(base + '/verify-phone/check', { phone, code: String(fields.code || '') });
              verification.phone = phone;
              verification.token = checked.verification_token;
            }
          } catch (error) {
            if (error instanceof AlbaBook.ApiError && error.fields) ui.showFieldErrors(form, error.fields);
            AlbaBook.toast(error.message || 'Could not verify your number.', 'danger');
            done();
            return;
          }
        }

        // One key per booking attempt: a retry/double-click replays to the
        // same appointment instead of double-booking (exactly-once).
        if (!state.idempotencyKey) state.idempotencyKey = randomId('bk-');

        const slot = state.slot;
        // The hold lapsed while they typed: try to take the time again first.
        if (!state.hold) {
          const ok = await holdSlot(slot);
          if (!ok) {
            AlbaBook.toast('That time was just taken. Pick one of the times shown.', 'danger');
            done();
            return;
          }
        }

        let attempt = 0;
        const send = () => AlbaBook.api.post(base + '/book', bookingPayload(fields));
        while (true) {
          try {
            const result = await send();
            stopHoldTimer();
            state.hold = null; // converted into the appointment
            showSuccess(result);
            state.idempotencyKey = null;
            done();
            return;
          } catch (error) {
            const code = error && error.code;
            if (code === 'HOLD_EXPIRED' && attempt === 0) {
              // Re-take the same time once and retry silently.
              attempt += 1;
              state.hold = null;
              if (await holdSlot(slot)) continue;
              AlbaBook.toast('That time was just taken. Pick one of the times shown.', 'danger');
              done();
              return;
            }
            if (code === 'NETWORK' && attempt === 0) {
              // Same idempotency key: a retry can never double-book.
              attempt += 1;
              await new Promise((resolve) => setTimeout(resolve, 1200));
              continue;
            }
            const details = conflictDetails(error);
            if (['SLOT_UNAVAILABLE', 'STAFF_UNAVAILABLE', 'RESOURCE_UNAVAILABLE', 'HOLD_EXPIRED'].includes(code)) {
              state.idempotencyKey = null;
              AlbaBook.toast(error.message || 'That time was just taken.', 'danger');
              showAlternatives(error.message, details.alternatives, details.nextAvailable);
              done();
              return;
            }
            if (Object.keys(details.fields).length) ui.showFieldErrors(form, details.fields);
            AlbaBook.toast((error && error.message) || 'Booking failed. Please try again.', 'danger');
            if (code === 'VERIFICATION_REQUIRED') resetVerification();
            done();
            return;
          }
        }
      });
    }

    /* --------------------------------------------------- success step */
    function showSuccess(result) {
      dots.forEach((dot) => dot.classList.add('is-done'));
      holdBanner.hidden = true;
      const host = panels.success;
      if (host) {
        // Auto-confirmed bookings say so; manual-approval ones keep the
        // "received, we'll confirm shortly" copy the template renders.
        if (result.status === 'confirmed') {
          host.querySelectorAll('[data-confirmed-text]').forEach((node) => {
            node.textContent = node.getAttribute('data-confirmed-text');
          });
        }
        const refEl = host.querySelector('[data-booking-reference]');
        if (refEl) refEl.textContent = result.reference;
        const whenEl = host.querySelector('[data-booking-when]');
        if (whenEl) {
          let day = state.date;
          try {
            day = new Date(state.date + 'T00:00:00').toLocaleDateString(document.documentElement.lang || 'en', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
          } catch (e) { /* keep ISO date */ }
          whenEl.textContent = day + ' · ' + state.slot.start_time;
        }
        const svcEl = host.querySelector('[data-booking-service]');
        if (svcEl) svcEl.textContent = state.service.name;
        const manageEl = host.querySelector('[data-booking-manage]');
        if (manageEl && result.manage_url) {
          manageEl.href = result.manage_url;
          manageEl.hidden = false;
        }
      }
      Object.entries(panels).forEach(([key, panel]) => {
        if (panel) panel.hidden = key !== 'success';
      });
      step = steps.length;
      if (host) host.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }

    // Leaving the page frees the time for the next customer right away.
    window.addEventListener('pagehide', () => {
      if (state.hold) releaseHold({ keepalive: true });
    });
    // Phones freeze timers in background tabs: re-check on return.
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') tickHold();
    });

    showStep(0);
  });
})();
