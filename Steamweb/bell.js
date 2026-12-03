//shows the red number on the bell when the user has unread alerts
async function loadBell() {
  const dot = document.getElementById("bellDot");
  if (dot == null) {
    return;
  }

  try {
    const response = await fetch("notifications.php");
    const result = await response.json();

    if (result.success && result.unread > 0) {
      dot.textContent = result.unread;
      dot.classList.remove("hidden");
    }
  } catch (error) {
  }
}

loadBell();