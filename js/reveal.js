// Появление при прокрутке: элемент с атрибутом data-reveal один раз получает класс is-revealed, когда показался на экране.
// Как он появляется, описано в CSS (components.css, раздел «Появление при прокрутке»).
// Элементы, показавшиеся одновременно (например, карточки одного ряда), получают номер --reveal-order,
// а CSS задерживает каждый следующий — так они появляются по очереди.
// Прячет элементы класс reveal-ready на <html>, его ставит только этот скрипт: если скрипт не загрузился, всё видно сразу.
// Если в системе включено «меньше анимаций», ничего не прячем и не следим.

function initReveal() {
  const items = document.querySelectorAll('[data-reveal]');
  const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  if (!items.length || calm || !('IntersectionObserver' in window)) return;

  const observer = new IntersectionObserver((entries) => {
    let order = 0;
    entries.forEach((entry) => {
      if (!entry.isIntersecting) return;
      entry.target.style.setProperty('--reveal-order', order);
      order += 1;
      entry.target.classList.add('is-revealed');
      observer.unobserve(entry.target);
    });
  }, {
    // Срабатывает, когда верх элемента поднялся выше нижних 10% экрана: появление видно, а не проходит у самого края
    rootMargin: '0px 0px -10% 0px',
  });

  document.documentElement.classList.add('reveal-ready');
  items.forEach((item) => observer.observe(item));
}

initReveal();
