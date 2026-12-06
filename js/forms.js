// Формы заявок: маска телефона, проверка полей, отправка в наш обработчик api/lead.php.
// «Дякуємо!» — только если обработчик ответил, что заявка принята; при любом сбое — сообщение с телефоном.
//
// Разметка: <form data-form novalidate> с полями name (необязательное) и phone (обязательное: 9 цифр после +380).
// Поле ссылается на свой <p class="form-error"> через aria-describedby; под кнопкой — <p class="form-error form-fail" hidden>
// (сбой отправки), последним в форме идёт <p class="form-success" hidden>.

function initForms() {
  const ENDPOINT = '/api/lead.php';
  // Обработчик сам ждёт Telegram до 10 с; дольше 15 с — считаем сбоем, иначе кнопка висела бы выключенной
  const TIMEOUT_MS = 15000;
  const PHONE_DIGITS = 9;
  // Буквы любого алфавита, пробел, апостроф (три вида) и дефис
  const NAME_PATTERN = /^[\p{L}\s'’ʼ-]+$/u;

  const MESSAGES = {
    phoneEmpty: 'Вкажіть номер телефону',
    phoneShort: `Номер має містити ${PHONE_DIGITS} цифр після +380`,
    nameInvalid: "Ім'я може містити лише літери, пробіл, апостроф і дефіс",
  };

  // Цифры номера после +380. Префиксы убираем сразу, как только они появились в начале, —
  // и при вставке целого номера, и при наборе по цифре (поле не даёт набрать больше 9 цифр,
  // поэтому ждать полного номера нельзя: «38067…» обрезалось бы до чужого «380671234»).
  function phoneDigits(value) {
    let digits = value.replace(/\D/g, '');
    // Международный префикс 00 и местный 0: после +380 номер с нуля не начинается
    digits = digits.replace(/^0+/, '');
    // Код страны (+380…, 00380…, 380…) или старый междугородний префикс «8 0XX…»:
    // после +380 номер не начинается ни с 380, ни с 80 (кроме бесплатных 0-800 — их для звонка не оставляют)
    if (digits.startsWith('380')) {
      digits = digits.slice(3);
    } else if (digits.startsWith('80')) {
      digits = digits.slice(1);
    }
    // Ноль, который шёл за префиксом («8 0XX…», «+380 0XX…»)
    digits = digits.replace(/^0+/, '');
    return digits.slice(0, PHONE_DIGITS);
  }

  // (67) 123-45-67 — по мере ввода; в конце строки разделитель не ставим, иначе Backspace «застревал» бы на нём
  function formatPhone(digits) {
    if (!digits) return '';
    let result = `(${digits.slice(0, 2)}`;
    if (digits.length > 2) result += `) ${digits.slice(2, 5)}`;
    if (digits.length > 5) result += `-${digits.slice(5, 7)}`;
    if (digits.length > 7) result += `-${digits.slice(7, 9)}`;
    return result;
  }

  function validate(input) {
    if (input.name === 'phone') {
      const count = phoneDigits(input.value).length;
      if (count === 0) return MESSAGES.phoneEmpty;
      if (count < PHONE_DIGITS) return MESSAGES.phoneShort;
      return '';
    }
    const name = input.value.trim();
    if (name && !NAME_PATTERN.test(name)) return MESSAGES.nameInvalid;
    return '';
  }

  function showError(input, message) {
    const error = document.getElementById(input.getAttribute('aria-describedby'));
    if (message) {
      input.setAttribute('aria-invalid', 'true');
    } else {
      input.removeAttribute('aria-invalid');
    }
    if (error) {
      error.textContent = message;
      error.hidden = !message;
    }
  }

  // Заявка для обработчика: метка формы, адрес страницы, имя, телефон в международном виде, ловушка для ботов
  function collect(form) {
    const data = new FormData(form);
    return {
      form: data.get('form') || '',
      page: location.pathname,
      name: (data.get('name') || '').trim(),
      phone: `+380${phoneDigits(data.get('phone') || '')}`,
      website: data.get('website') || '',
    };
  }

  // Успех — только ответ 2xx с {"ok":true}. Всё остальное (нет сети, таймаут, ошибка сервера, отказ
  // обработчика, ответ не JSON) заканчивается исключением — его ловит обработчик отправки формы
  async function sendLead(lead) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), TIMEOUT_MS);
    try {
      const response = await fetch(ENDPOINT, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(lead),
        signal: controller.signal,
      });
      const result = await response.json();
      if (!response.ok || result.ok !== true) throw new Error(`Заявку не прийнято: ${response.status}`);
    } finally {
      clearTimeout(timer);
    }
  }

  function fieldsOf(form) {
    return [...form.querySelectorAll('input[name="name"], input[name="phone"]')];
  }

  function showSuccess(form) {
    const success = form.querySelector('.form-success');
    form.classList.add('is-sent');
    success.hidden = false;
    // Кнопка исчезла — переводим фокус на сообщение, его же прочитает программа экранного чтения
    success.focus();
  }

  // Сообщение о сбое отправки: role="alert" в разметке — его прочитает программа экранного чтения
  function showFail(form, visible) {
    const fail = form.querySelector('.form-fail');
    if (fail) fail.hidden = !visible;
  }

  function resetForm(form) {
    form.reset();
    form.classList.remove('is-sent');
    form.querySelector('.form-success').hidden = true;
    showFail(form, false);
    fieldsOf(form).forEach((input) => showError(input, ''));
  }

  document.querySelectorAll('form[data-form]').forEach((form) => {
    const fields = fieldsOf(form);
    const button = form.querySelector('[type="submit"]');

    fields.forEach((input) => {
      input.addEventListener('input', () => {
        if (input.name === 'phone') input.value = formatPhone(phoneDigits(input.value));
        // Ошибка исчезает, как только поле исправили; новых ошибок до нажатия кнопки не показываем
        if (input.hasAttribute('aria-invalid')) showError(input, validate(input));
      });
    });

    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const errors = fields.map((input) => {
        const message = validate(input);
        showError(input, message);
        return message;
      });
      const firstInvalid = fields.find((_, i) => errors[i]);
      if (firstInvalid) {
        firstInvalid.focus();
        return;
      }

      // Пока заявка отправляется, кнопка выключена — второй раз её не нажать
      showFail(form, false);
      button.disabled = true;
      try {
        await sendLead(collect(form));
        showSuccess(form);
      } catch {
        // Причину посетителю не показываем: введённое остаётся в полях, можно повторить или позвонить
        showFail(form, true);
      } finally {
        button.disabled = false;
      }
    });

    // В модальном окне после закрытия отправленная форма возвращается в начальный вид;
    // у неотправленной стираем только сообщение о сбое, введённое не трогаем — закрыть окно можно и случайно
    const dialog = form.closest('dialog');
    if (dialog) {
      dialog.addEventListener('close', () => {
        if (form.classList.contains('is-sent')) {
          resetForm(form);
        } else {
          showFail(form, false);
        }
      });
    }
  });
}

initForms();
