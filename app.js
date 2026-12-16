const menu = document.getElementById('menu');
const nav = document.getElementById('nav');
if (menu && nav) menu.onclick = () => nav.classList.toggle('open');
document.querySelectorAll('#nav a').forEach(a => a.onclick = () => nav.classList.remove('open'));
const year = document.getElementById('year');
if (year) year.textContent = new Date().getFullYear();
if ('IntersectionObserver' in window) {
  const observer = new IntersectionObserver(entries => entries.forEach(entry => {
    if (entry.isIntersecting) {
      entry.target.classList.add('visible');
      observer.unobserve(entry.target);
    }
  }), {threshold: .08});
  document.querySelectorAll('.section-index,.intro-grid,.feature-grid,.mentor-top,.pillars,.mentor-bottom,.detox-head,.detox-products').forEach(el => {
    el.classList.add('reveal'); observer.observe(el);
  });
}
document.querySelectorAll('[data-pay]').forEach(button => {
  button.addEventListener('click', () => {
    const url = new URL('checkout.php', location.href);
    url.searchParams.set('produto', button.dataset.pay);
    location.assign(url.href);
  });
});
