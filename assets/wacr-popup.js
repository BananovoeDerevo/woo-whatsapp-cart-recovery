(function () {
  "use strict";

  var config = window.WACRPopup || {};
  var strings = config.strings || {};
  var modal = null;
  var form = null;
  var status = null;
  var submitButton = null;

  function text(key, fallback) {
    return strings[key] || fallback;
  }

  function hasSavedContact() {
    try {
      if (window.localStorage.getItem("wacr_contact_saved") === "1") {
        return true;
      }
    } catch (e) {
      /* localStorage can be unavailable in some privacy modes. */
    }

    var email = document.querySelector('input[name="billing_email"]');
    var phone = document.querySelector('input[name="billing_phone"]');
    var emailValue = email && email.value ? email.value.trim() : "";
    var phoneValue = phone && phone.value ? phone.value.replace(/\D/g, "") : "";
    return emailValue.indexOf("@") !== -1 || phoneValue.length >= 7;
  }

  function isDismissed() {
    try {
      return window.sessionStorage.getItem("wacr_popup_dismissed") === "1";
    } catch (e) {
      return false;
    }
  }

  function dismiss() {
    try {
      window.sessionStorage.setItem("wacr_popup_dismissed", "1");
    } catch (e) {
      /* Ignore storage failures. */
    }
  }

  function ensureModal() {
    if (modal) {
      return modal;
    }

    modal = document.createElement("div");
    modal.className = "wacr-popup-overlay";
    modal.style.display = "none";
    modal.innerHTML =
      '<div class="wacr-popup" role="dialog" aria-modal="true" aria-labelledby="wacr-popup-title">' +
      '<button type="button" class="wacr-popup-close" aria-label="' + escapeHtml(text("close", "Close")) + '">&times;</button>' +
      '<h2 id="wacr-popup-title">' + escapeHtml(text("title", "Save your cart")) + "</h2>" +
      "<p>" + escapeHtml(text("body", "Add your email and WhatsApp number and we will remind you to finish checkout.")) + "</p>" +
      '<form class="wacr-popup-form" method="post" novalidate>' +
      '<label>' + escapeHtml(text("email_label", "Email")) +
      '<input required type="email" name="wacr_email" autocomplete="email"></label>' +
      '<label>' + escapeHtml(text("phone_label", "WhatsApp phone (with country code)")) +
      '<input required type="tel" name="wacr_phone" autocomplete="tel" placeholder="+34 600 000 000"></label>' +
      '<p class="wacr-popup-note">' + escapeHtml(text("consent_note", "We will only use these details for this cart reminder.")) + "</p>" +
      '<div class="wacr-popup-status" role="status" aria-live="polite"></div>' +
      '<button type="submit" class="wacr-popup-submit">' + escapeHtml(text("submit", "Save cart & remind me")) + "</button>" +
      "</form></div>";

    document.body.appendChild(modal);
    form = modal.querySelector(".wacr-popup-form");
    status = modal.querySelector(".wacr-popup-status");
    submitButton = modal.querySelector(".wacr-popup-submit");

    modal.querySelector(".wacr-popup-close").addEventListener("click", function () {
      dismiss();
      closeModal();
    });
    modal.addEventListener("click", function (event) {
      if (event.target === modal) {
        dismiss();
        closeModal();
      }
    });
    form.addEventListener("submit", submitForm);
    document.addEventListener("keydown", function (event) {
      if (event.key === "Escape" && modal && modal.style.display !== "none") {
        dismiss();
        closeModal();
      }
    });

    return modal;
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (ch) {
      return {
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#39;"
      }[ch];
    });
  }

  function setStatus(message, isError) {
    if (!status) return;
    status.textContent = message || "";
    status.className = "wacr-popup-status" + (isError ? " wacr-popup-error" : " wacr-popup-success");
  }

  function openModal() {
    if (hasSavedContact() || isDismissed()) {
      return;
    }
    ensureModal();
    modal.style.display = "flex";
    setStatus("", false);
    var emailInput = form.querySelector('input[name="wacr_email"]');
    if (emailInput) {
      window.setTimeout(function () { emailInput.focus(); }, 30);
    }
  }

  function closeModal() {
    if (modal) {
      modal.style.display = "none";
    }
  }

  function submitForm(event) {
    event.preventDefault();
    var emailInput = form.querySelector('input[name="wacr_email"]');
    var phoneInput = form.querySelector('input[name="wacr_phone"]');
    var email = emailInput ? emailInput.value.trim() : "";
    var phone = phoneInput ? phoneInput.value.trim() : "";

    if (email.indexOf("@") === -1 || phone.replace(/\D/g, "").length < 7) {
      setStatus(text("error_invalid", "Please enter a valid email and phone number."), true);
      return;
    }

    submitButton.disabled = true;
    setStatus("", false);

    var payload = new URLSearchParams();
    payload.set("action", "wacr_popup_capture");
    payload.set("nonce", config.nonce || "");
    payload.set("wacr_email", email);
    payload.set("wacr_phone", phone);

    fetch(config.ajaxUrl || "/wp-admin/admin-ajax.php", {
      method: "POST",
      credentials: "same-origin",
      headers: { "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8" },
      body: payload.toString()
    })
      .then(function (response) { return response.json(); })
      .then(function (data) {
        if (!data || !data.success) {
          var code = data && data.data && data.data.code;
          setStatus(code === "invalid" ? text("error_invalid", "Please enter a valid email and phone number.") : text("error_generic", "Could not save your cart. Please try again."), true);
          submitButton.disabled = false;
          return;
        }
        try {
          window.localStorage.setItem("wacr_contact_saved", "1");
        } catch (e) { /* Ignore. */ }
        setStatus(text("success", "Cart saved. We will remind you before checkout closes."), false);
        window.setTimeout(closeModal, 1200);
      })
      .catch(function () {
        setStatus(text("error_generic", "Could not save your cart. Please try again."), true);
        submitButton.disabled = false;
      });
  }

  // Remember that an add-to-cart just happened. This also covers stores that
  // redirect to the cart page after adding a product (normal page reload).
  document.addEventListener("click", function (event) {
    var target = event.target && event.target.closest
      ? event.target.closest(".single_add_to_cart_button, .add_to_cart_button, button[name='add-to-cart'], input[name='add-to-cart']")
      : null;
    if (target) {
      try {
        window.sessionStorage.setItem("wacr_cart_action", "1");
      } catch (e) { /* Ignore. */ }
    }
  }, true);

  // WooCommerce AJAX add-to-cart refreshes fragments without a page reload.
  document.addEventListener("wc_fragments_refreshed", function () {
    openModal();
  });

  document.addEventListener("input", function (event) {
    var target = event.target;
    if (!target || !target.name) return;
    if (target.name === "billing_email" || target.name === "billing_phone") {
      var value = (target.value || "").trim();
      if ((target.name === "billing_email" && value.indexOf("@") !== -1) || value.replace(/\D/g, "").length >= 7) {
        try {
          window.localStorage.setItem("wacr_contact_saved", "1");
        } catch (e) { /* Ignore. */ }
      }
    }
  });

  function init() {
    var shouldOpen = false;
    try {
      shouldOpen = window.sessionStorage.getItem("wacr_cart_action") === "1";
      if (shouldOpen) {
        window.sessionStorage.removeItem("wacr_cart_action");
      }
    } catch (e) { /* Ignore. */ }
    if (shouldOpen) {
      openModal();
    }
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
