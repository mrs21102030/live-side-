/* AutoWebix Mobile-Only Interactive Enhancements (Desktop >= 992px 100% Untouched) */
(function () {
  function initMobilePortfolioSlider() {
    var container = document.querySelector('.portfolio-two__carousel-container');
    if (!container || container.querySelector('.ro-mob-portfolio-slider')) return;

    var rawCards = container.querySelectorAll('.portfolio-two__carousel .portfolio-two__box > li');
    if (!rawCards.length) return;

    // Collect unique portfolio cards (dedupe owl/repeated items by title text)
    var seen = {};
    var cards = [];
    rawCards.forEach(function (li) {
      var bgEl = li.querySelector('.single-portfolio-two__bg');
      var bgStyle = bgEl ? (bgEl.getAttribute('style') || '') : '';
      var titleEl = li.querySelector('.portfolio-two__title-2 a') || li.querySelector('.portfolio-two__title a');
      var descEl = li.querySelector('.portfolio-two__text');
      var titleText = titleEl ? titleEl.textContent.replace(/\s+/g, ' ').trim() : 'Featured Project';
      var href = titleEl ? (titleEl.getAttribute('href') || 'portfolio-details.html') : 'portfolio-details.html';
      var descText = descEl ? descEl.textContent.replace(/\s+/g, ' ').trim() : 'Explore how we empowered ambitious businesses with scalable digital engineering.';
      if (!seen[titleText]) {
        seen[titleText] = true;
        cards.push({ bgStyle: bgStyle, title: titleText, href: href, desc: descText });
      }
    });

    if (!cards.length) return;

    var slider = document.createElement('div');
    slider.className = 'ro-mob-portfolio-slider';
    slider.setAttribute('aria-label', 'Portfolio Showcase');

    var track = document.createElement('div');
    track.className = 'ro-mob-pf-track';

    cards.forEach(function (c, idx) {
      var slide = document.createElement('article');
      slide.className = 'ro-mob-pf-card' + (idx === 0 ? ' is-active' : '');
      slide.innerHTML =
        '<div class="ro-mob-pf-bg" style="' + c.bgStyle.replace(/"/g, '&quot;') + '"></div>' +
        '<div class="ro-mob-pf-overlay"></div>' +
        '<a class="ro-mob-pf-arrow" href="' + c.href + '" aria-label="View ' + c.title.replace(/"/g, '') + '"><span class="icon-right-arrow-1"></span></a>' +
        '<div class="ro-mob-pf-body">' +
          '<span class="ro-mob-pf-badge">Case Study 0' + (idx + 1) + '</span>' +
          '<h3 class="ro-mob-pf-title"><a href="' + c.href + '">' + c.title + '</a></h3>' +
          '<p class="ro-mob-pf-desc">' + c.desc + '</p>' +
          '<a class="ro-mob-pf-link" href="' + c.href + '">View Project Details <span class="icon-right-arrow"></span></a>' +
        '</div>';
      track.appendChild(slide);
    });

    var controls = document.createElement('div');
    controls.className = 'ro-mob-pf-controls';

    var dotsWrap = document.createElement('div');
    dotsWrap.className = 'ro-mob-pf-dots';
    cards.forEach(function (_, idx) {
      var dot = document.createElement('button');
      dot.type = 'button';
      dot.className = 'ro-mob-pf-dot' + (idx === 0 ? ' is-active' : '');
      dot.setAttribute('aria-label', 'Slide ' + (idx + 1));
      dot.addEventListener('click', function () { goTo(idx, true); });
      dotsWrap.appendChild(dot);
    });

    var navWrap = document.createElement('div');
    navWrap.className = 'ro-mob-pf-nav';
    var counter = document.createElement('span');
    counter.className = 'ro-mob-pf-counter';
    counter.textContent = '1 / ' + cards.length;

    var prevBtn = document.createElement('button');
    prevBtn.type = 'button';
    prevBtn.className = 'ro-mob-pf-btn';
    prevBtn.setAttribute('aria-label', 'Previous project');
    prevBtn.innerHTML = '&#8592;';

    var nextBtn = document.createElement('button');
    nextBtn.type = 'button';
    nextBtn.className = 'ro-mob-pf-btn';
    nextBtn.setAttribute('aria-label', 'Next project');
    nextBtn.innerHTML = '&#8594;';

    navWrap.appendChild(counter);
    navWrap.appendChild(prevBtn);
    navWrap.appendChild(nextBtn);

    controls.appendChild(dotsWrap);
    controls.appendChild(navWrap);

    slider.appendChild(track);
    slider.appendChild(controls);
    container.appendChild(slider);

    var current = 0;
    var slides = track.querySelectorAll('.ro-mob-pf-card');
    var dots = dotsWrap.querySelectorAll('.ro-mob-pf-dot');
    var timer = null;

    function goTo(index, userAction) {
      current = (index + cards.length) % cards.length;
      slides.forEach(function (s, i) {
        s.classList.toggle('is-active', i === current);
      });
      dots.forEach(function (d, i) {
        d.classList.toggle('is-active', i === current);
      });
      counter.textContent = (current + 1) + ' / ' + cards.length;
      if (userAction) restartAuto();
    }

    prevBtn.addEventListener('click', function () { goTo(current - 1, true); });
    nextBtn.addEventListener('click', function () { goTo(current + 1, true); });

    // Touch swipe support
    var startX = 0;
    track.addEventListener('touchstart', function (e) {
      startX = e.touches[0].clientX;
    }, { passive: true });
    track.addEventListener('touchend', function (e) {
      var diff = e.changedTouches[0].clientX - startX;
      if (Math.abs(diff) > 40) {
        goTo(diff < 0 ? current + 1 : current - 1, true);
      }
    }, { passive: true });

    function restartAuto() {
      if (timer) clearInterval(timer);
      timer = setInterval(function () {
        if (window.innerWidth <= 991) goTo(current + 1, false);
      }, 5500);
    }
    restartAuto();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMobilePortfolioSlider);
  } else {
    initMobilePortfolioSlider();
  }
})();
