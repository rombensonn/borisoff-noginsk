(() => {
  const PHONE_LINK = 'tel:+79168190350';
  const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

  const qs = (selector, root = document) => root.querySelector(selector);
  const qsa = (selector, root = document) => [...root.querySelectorAll(selector)];

  const setYear = () => {
    const target = qs('[data-year]');
    if (target) target.textContent = new Date().getFullYear();
  };

  const setupMenu = () => {
    const button = qs('[data-menu-toggle]');
    const nav = qs('[data-nav]');
    if (!button || !nav) return;

    button.addEventListener('click', () => {
      const isOpen = nav.classList.toggle('is-open');
      document.body.classList.toggle('menu-open', isOpen);
      button.setAttribute('aria-expanded', String(isOpen));
      button.setAttribute('aria-label', isOpen ? 'Закрыть меню' : 'Открыть меню');
    });

    qsa('a', nav).forEach((link) => {
      link.addEventListener('click', () => {
        nav.classList.remove('is-open');
        document.body.classList.remove('menu-open');
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('aria-label', 'Открыть меню');
      });
    });
  };

  const setupReveal = () => {
    const items = qsa('.reveal');
    if (!items.length) return;

    if (!('IntersectionObserver' in window)) {
      items.forEach((item) => item.classList.add('is-visible'));
      return;
    }

    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('is-visible');
        observer.unobserve(entry.target);
      });
    }, { threshold: 0.14, rootMargin: '0px 0px -40px 0px' });

    items.forEach((item) => observer.observe(item));
  };

  const normalizePhone = (value) => {
    let digits = value.replace(/\D/g, '');
    if (digits.startsWith('8')) digits = `7${digits.slice(1)}`;
    if (digits.startsWith('9')) digits = `7${digits}`;
    return digits.slice(0, 11);
  };

  const formatPhone = (value) => {
    const digits = normalizePhone(value);
    if (!digits) return '';

    const body = digits.startsWith('7') ? digits.slice(1) : digits;
    const part1 = body.slice(0, 3);
    const part2 = body.slice(3, 6);
    const part3 = body.slice(6, 8);
    const part4 = body.slice(8, 10);

    let result = '+7';
    if (part1) result += ` (${part1}`;
    if (part1.length === 3) result += ')';
    if (part2) result += ` ${part2}`;
    if (part3) result += `-${part3}`;
    if (part4) result += `-${part4}`;
    return result;
  };

  const setupPhoneMasks = () => {
    qsa('input[type="tel"]').forEach((input) => {
      input.addEventListener('input', () => {
        input.value = formatPhone(input.value);
      });
      input.addEventListener('blur', () => {
        input.value = formatPhone(input.value);
      });
    });
  };

  const fetchCsrfToken = async () => {
    try {
      const response = await fetch('api/csrf.php', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { Accept: 'application/json' }
      });
      if (!response.ok) return '';
      const data = await response.json();
      return data.csrf_token || '';
    } catch {
      return '';
    }
  };

  const fillTrackingFields = (form, csrfToken) => {
    const urlParams = new URLSearchParams(window.location.search);
    const pageUrl = form.elements.page_url;
    if (pageUrl) pageUrl.value = window.location.href;

    UTM_KEYS.forEach((key) => {
      const field = form.elements[key];
      if (field) field.value = urlParams.get(key) || '';
    });

    const csrf = form.elements.csrf_token;
    if (csrf) csrf.value = csrfToken;
  };

  const setFieldError = (form, field, message) => {
    if (!field) return;
    const wrapper = field.closest('.field');
    if (wrapper) wrapper.classList.toggle('has-error', Boolean(message));
    const name = field.name;
    const error = qs(`[data-error-for="${name}"]`, form);
    if (error) error.textContent = message || '';
    if (message) {
      const id = error?.id || `${name}-${Math.random().toString(16).slice(2)}-error`;
      if (error) error.id = id;
      field.setAttribute('aria-describedby', id);
      field.setAttribute('aria-invalid', 'true');
    } else {
      field.removeAttribute('aria-invalid');
    }
  };

  const setConsentError = (form, message) => {
    const error = qs('[data-error-for="consents"]', form);
    if (error) error.textContent = message || '';
  };

  const clearErrors = (form) => {
    qsa('.field', form).forEach((field) => field.classList.remove('has-error'));
    qsa('.field-error', form).forEach((error) => {
      error.textContent = '';
    });
    qsa('[aria-invalid="true"]', form).forEach((field) => field.removeAttribute('aria-invalid'));
  };

  const validateForm = (form) => {
    clearErrors(form);
    const errors = [];

    qsa('[required]', form).forEach((field) => {
      if (field.type === 'checkbox') return;
      const value = String(field.value || '').trim();
      if (!value) {
        errors.push(field);
        setFieldError(form, field, 'Заполните поле.');
      }
    });

    const name = form.elements.name;
    if (name && name.value.trim() && name.value.trim().length < 2) {
      errors.push(name);
      setFieldError(form, name, 'Укажите имя от 2 символов.');
    }

    const phone = form.elements.phone;
    if (phone) {
      const digits = normalizePhone(phone.value);
      if (!digits || digits.length !== 11 || !digits.startsWith('7')) {
        errors.push(phone);
        setFieldError(form, phone, 'Укажите российский телефон в формате +7.');
      }
    }

    const message = form.elements.message;
    if (message && message.value.trim().length > 1200) {
      errors.push(message);
      setFieldError(form, message, 'Сократите описание до 1200 символов.');
    }

    const consentData = form.elements.consent_personal_data;
    const consentPolicy = form.elements.consent_policy;
    if (!consentData?.checked || !consentPolicy?.checked) {
      setConsentError(form, 'Нужно отметить оба согласия.');
      errors.push(consentData || consentPolicy);
    }

    if (errors[0]) errors[0].focus({ preventScroll: false });
    return errors.length === 0;
  };

  const setSubmitState = (form, isLoading) => {
    const button = qs('button[type="submit"]', form);
    if (!button) return;
    button.dataset.originalText ||= button.textContent;
    button.textContent = isLoading ? 'Отправляем...' : button.dataset.originalText;
    button.disabled = isLoading || !areConsentsChecked(form);
  };

  const areConsentsChecked = (form) => {
    return Boolean(form.elements.consent_personal_data?.checked && form.elements.consent_policy?.checked);
  };

  const updateConsentState = (form) => {
    const button = qs('button[type="submit"]', form);
    if (button) button.disabled = !areConsentsChecked(form);
    if (areConsentsChecked(form)) setConsentError(form, '');
  };

  const showSuccess = (form) => {
    const template = qs('#success-template');
    if (!template) return;
    const success = template.content.cloneNode(true);
    form.replaceChildren(success);
  };

  const showStatus = (form, message, isError = false) => {
    const status = qs('.form-status', form);
    if (!status) return;
    status.textContent = message;
    status.classList.toggle('is-error', isError);
  };

  const setupForms = async () => {
    const forms = qsa('[data-lead-form]');
    if (!forms.length) return;
    const csrfToken = await fetchCsrfToken();

    forms.forEach((form) => {
      fillTrackingFields(form, csrfToken);
      updateConsentState(form);

      qsa('input[type="checkbox"]', form).forEach((checkbox) => {
        checkbox.addEventListener('change', () => updateConsentState(form));
      });

      qsa('input, textarea, select', form).forEach((field) => {
        field.addEventListener('blur', () => {
          if (field.required && field.type !== 'checkbox' && !String(field.value || '').trim()) {
            setFieldError(form, field, 'Заполните поле.');
          } else {
            setFieldError(form, field, '');
          }
        });
      });

      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        fillTrackingFields(form, csrfToken);
        if (!validateForm(form)) return;

        setSubmitState(form, true);
        showStatus(form, '');

        try {
          const response = await fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { Accept: 'application/json' }
          });
          const data = await response.json().catch(() => ({}));

          if (!response.ok || !data.success) {
            const fallback = response.status === 429
              ? 'Заявка уже отправлена. Попробуйте позже или позвоните по телефону.'
              : 'Не удалось отправить заявку. Проверьте поля или позвоните в сервис.';
            showStatus(form, data.message || fallback, true);
            setSubmitState(form, false);
            return;
          }

          showSuccess(form);
        } catch {
          showStatus(form, 'Не удалось отправить заявку. Попробуйте позже или позвоните по телефону.', true);
          setSubmitState(form, false);
        }
      });
    });
  };

  const setupProblemButtons = () => {
    qsa('[data-fill-problem]').forEach((button) => {
      button.addEventListener('click', () => {
        const text = button.getAttribute('data-fill-problem') || '';
        const target = qs('#lead-final');
        const form = qs('#lead-final [data-lead-form]');
        if (!form) return;

        if (form.elements.message) form.elements.message.value = text;
        if (form.elements.service_type) form.elements.service_type.value = 'Диагностика';
        target?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        setTimeout(() => form.elements.phone?.focus(), 360);
      });
    });
  };

  document.addEventListener('DOMContentLoaded', () => {
    setYear();
    setupMenu();
    setupReveal();
    setupPhoneMasks();
    setupProblemButtons();
    setupForms();
  });

  window.BorisoffLanding = {
    normalizePhone,
    formatPhone
  };
})();
