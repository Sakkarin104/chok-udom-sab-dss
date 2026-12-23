    </main>
            <footer class="site-footer">
                <div class="site-footer__inner">
                    <div class="site-footer__brand">
                        <img src="assets/img/logo.png" alt="โลโก้ล๊งโชคอุดมทรัพย์" class="site-footer__logo">
                        <strong>ล๊งโชคอุดมทรัพย์</strong>
                    </div>
                    <p>ระบบสนับสนุนการตัดสินใจ (DSS)</p>
                </div>
            </footer>
        </div>
    </div>
    <script>
        (function () {
            var siteHeader = document.querySelector('.site-header');
            if (siteHeader) {
                var updateHeaderElevation = function () {
                    siteHeader.classList.toggle('is-scrolled', window.scrollY > 20);
                };
                window.addEventListener('scroll', updateHeaderElevation, { passive: true });
                updateHeaderElevation();
            }

            var revealItems = document.querySelectorAll('[data-reveal]');
            if ('IntersectionObserver' in window) {
                var revealObserver = new IntersectionObserver(function (entries, observer) {
                    entries.forEach(function (entry) {
                        if (entry.isIntersecting) {
                            entry.target.classList.add('is-revealed');
                            observer.unobserve(entry.target);
                        }
                    });
                }, { threshold: 0.12 });
                revealItems.forEach(function (item) {
                    item.classList.add('reveal-ready');
                    revealObserver.observe(item);
                });
            } else {
                revealItems.forEach(function (item) {
                    item.classList.add('is-revealed');
                });
            }

            document.querySelectorAll('.js-count-up').forEach(function (counter) {
                var target = Number(counter.getAttribute('data-count-up'));
                if (!Number.isFinite(target) || !('requestAnimationFrame' in window)) {
                    return;
                }
                var startedAt = null;
                var animateCount = function (timestamp) {
                    if (startedAt === null) {
                        startedAt = timestamp;
                    }
                    var progress = Math.min((timestamp - startedAt) / 900, 1);
                    var eased = 1 - Math.pow(1 - progress, 3);
                    counter.textContent = (target * eased).toLocaleString('en-US', {
                        minimumFractionDigits: 2,
                        maximumFractionDigits: 2,
                    });
                    if (progress < 1) {
                        window.requestAnimationFrame(animateCount);
                    }
                };
                window.requestAnimationFrame(animateCount);
            });
        }());
    </script>
</body>
</html>
