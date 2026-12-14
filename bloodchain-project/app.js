// Warn live when a temperature is outside the safe range.
// Keep these two numbers the same as TEMP_MIN / TEMP_MAX in lib.php.
const TEMP_MIN = 1.0, TEMP_MAX = 6.0;

document.querySelectorAll('[data-temp]').forEach(input => {
  const hint = input.closest('form').querySelector('[data-temp-hint]');
  const check = () => {
    const t = parseFloat(input.value);
    const bad = isNaN(t) || t < TEMP_MIN || t > TEMP_MAX;
    hint.textContent = bad
      ? 'Outside ' + TEMP_MIN + '–' + TEMP_MAX + ' °C. Saving will quarantine this unit.'
      : 'Within the safe range (' + TEMP_MIN + '–' + TEMP_MAX + ' °C).';
    hint.classList.toggle('error', bad);
  };
  input.addEventListener('input', check);
  check();
});
