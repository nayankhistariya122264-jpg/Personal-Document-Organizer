<?php

// Single-file PHP Document Organizer (Beginner Friendly)
// Configure your database here
$DB_HOST = 'localhost';
$DB_USER = 'root';
$DB_PASS = '';
$DB_NAME = 'doc_organizer';

// Start session
if (session_status() === PHP_SESSION_NONE) {
	session_start();
}

// Simple helpers
function h($str) {
	return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}
function is_logged_in() {
	return isset($_SESSION['user_id']);
}
function require_login() {
	if (!is_logged_in()) {
		header('Location: ?page=login');
		exit();
	}
}
function current_user_id() {
	return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

// Connect DB
$mysqli = @new mysqli($DB_HOST, $DB_USER, $DB_PASS);
if ($mysqli->connect_errno) {
	die('Failed to connect to MySQL: ' . $mysqli->connect_error);
}

// Create database if it doesn't exist
$mysqli->query("CREATE DATABASE IF NOT EXISTS `$DB_NAME` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$mysqli->select_db($DB_NAME);
$mysqli->set_charset('utf8mb4');

// Create tables if they don't exist
$create_users_table = "CREATE TABLE IF NOT EXISTS `users` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(190) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$create_documents_table = "CREATE TABLE IF NOT EXISTS `documents` (
  `id` INT(11) NOT NULL AUTO_INCREMENT,
  `user_id` INT(11) NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `category` VARCHAR(100) DEFAULT NULL,
  `tags` VARCHAR(255) DEFAULT NULL,
  `original_name` VARCHAR(255) NOT NULL,
  `stored_name` VARCHAR(255) NOT NULL,
  `mime_type` VARCHAR(100) DEFAULT NULL,
  `size_bytes` INT(11) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`),
  CONSTRAINT `documents_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$mysqli->query($create_users_table);
$mysqli->query($create_documents_table);

// Flash notice
$notice = '';
if (isset($_SESSION['notice'])) {
	$notice = $_SESSION['notice'];
	unset($_SESSION['notice']);
}

// Simple router
$page = $_GET['page'] ?? (is_logged_in() ? 'dashboard' : 'home');

// Handle logout early
if ($page === 'logout') {
	session_destroy();
	header('Location: ?page=login');
	exit();
}

// Handle download early (sends file)
if ($page === 'download') {
	require_login();
	$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
	$uid = current_user_id();
	$stmt = $mysqli->prepare('SELECT original_name, stored_name, mime_type FROM documents WHERE id = ? AND user_id = ? LIMIT 1');
	$stmt->bind_param('ii', $id, $uid);
	$stmt->execute();
	$stmt->bind_result($original, $stored, $mime);
	if ($stmt->fetch()) {
		$path = __DIR__ . '/uploads/' . $stored;
		if (is_file($path)) {
			$mimeType = $mime ?: 'application/octet-stream';
			header('Content-Description: File Transfer');
			header('Content-Type: ' . $mimeType);
			header('Content-Disposition: attachment; filename="' . basename($original) . '"');
			header('Content-Length: ' . filesize($path));
			readfile($path);
			exit();
		}
	}
	$stmt->close();
	http_response_code(404);
	echo 'File not found';
	exit();
}

// Handle delete document
if ($page === 'delete') {
	require_login();
	$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
	$uid = current_user_id();
	$stmt = $mysqli->prepare('SELECT stored_name FROM documents WHERE id = ? AND user_id = ? LIMIT 1');
	$stmt->bind_param('ii', $id, $uid);
	$stmt->execute();
	$stmt->bind_result($stored);
	if ($stmt->fetch()) {
		$stmt->close();
		$path = __DIR__ . '/uploads/' . $stored;
		$delStmt = $mysqli->prepare('DELETE FROM documents WHERE id = ? AND user_id = ?');
		$delStmt->bind_param('ii', $id, $uid);
		$delStmt->execute();
		$delStmt->close();
		if (is_file($path)) { @unlink($path); }
		$_SESSION['notice'] = 'Document deleted.';
	} else {
		$stmt->close();
		$_SESSION['notice'] = 'Document not found.';
	}
	header('Location: ?page=dashboard');
	exit();
}

// Process forms
$errors = [];
if ($page === 'signup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$name = trim($_POST['name'] ?? '');
	$email = trim($_POST['email'] ?? '');
	$password = $_POST['password'] ?? '';
	$confirm = $_POST['confirm'] ?? '';
	if ($name === '' || $email === '' || $password === '') { $errors[] = 'All fields are required.'; }
	if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors[] = 'Invalid email format.'; }
	if ($password !== $confirm) { $errors[] = 'Passwords do not match.'; }
	if (!$errors) {
		$stmt = $mysqli->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
		$stmt->bind_param('s', $email);
		$stmt->execute();
		$stmt->store_result();
		if ($stmt->num_rows > 0) { $errors[] = 'Email already registered.'; }
		$stmt->close();
	}
	if (!$errors) {
		$hash = password_hash($password, PASSWORD_DEFAULT);
		$stmt = $mysqli->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)');
		$stmt->bind_param('sss', $name, $email, $hash);
		if ($stmt->execute()) {
			$newId = $stmt->insert_id;
			$stmt->close();
			// Redirect to login and auto-login
			$_SESSION['autologin_user_id'] = (int)$newId;
			$_SESSION['autologin_user_name'] = $name;
			header('Location: ?page=login&autologin=1');
			exit();
		} else {
			$errors[] = 'Registration failed.';
			$stmt->close();
		}
	}
}

if ($page === 'login') {
	// Handle auto-login after signup
	if (isset($_GET['autologin']) && isset($_SESSION['autologin_user_id'])) {
		$_SESSION['user_id'] = (int)$_SESSION['autologin_user_id'];
		$_SESSION['user_name'] = $_SESSION['autologin_user_name'] ?? '';
		unset($_SESSION['autologin_user_id'], $_SESSION['autologin_user_name']);
		header('Location: ?page=dashboard');
		exit();
	}
}

if ($page === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$email = trim($_POST['email'] ?? '');
	$password = $_POST['password'] ?? '';
	if ($email === '' || $password === '') { $errors[] = 'Email and password are required.'; }
	if (!$errors) {
		$stmt = $mysqli->prepare('SELECT id, password_hash, name FROM users WHERE email = ? LIMIT 1');
		$stmt->bind_param('s', $email);
		$stmt->execute();
		$stmt->bind_result($uid, $hash, $name);
		if ($stmt->fetch() && password_verify($password, $hash)) {
			$_SESSION['user_id'] = (int)$uid;
			$_SESSION['user_name'] = $name;
			header('Location: ?page=dashboard');
			exit();
		}
		$errors[] = 'Invalid credentials.';
		$stmt->close();
	}
}

if ($page === 'upload' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	require_login();
	$title = trim($_POST['title'] ?? '');
	$category = trim($_POST['category'] ?? '');
	$tags = trim($_POST['tags'] ?? '');
	if ($title === '') { $errors[] = 'Title is required.'; }
	if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) { $errors[] = 'Please select a file to upload.'; }
	if (!$errors) {
		$originalName = $_FILES['file']['name'];
		$tmpPath = $_FILES['file']['tmp_name'];
		$mime = $_FILES['file']['type'] ?? null;
		$size = (int)($_FILES['file']['size'] ?? 0);
		$ext = pathinfo($originalName, PATHINFO_EXTENSION);
		$storedName = uniqid('doc_', true) . ($ext ? ('.' . $ext) : '');
		$dest = __DIR__ . '/uploads/' . $storedName;
		if (move_uploaded_file($tmpPath, $dest)) {
			$uid = current_user_id();
			$stmt = $mysqli->prepare('INSERT INTO documents (user_id, title, category, tags, original_name, stored_name, mime_type, size_bytes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
			$stmt->bind_param('issssssi', $uid, $title, $category, $tags, $originalName, $storedName, $mime, $size);
			if ($stmt->execute()) {
				$_SESSION['notice'] = 'Upload successful.';
				header('Location: ?page=dashboard');
				exit();
			}
			$stmt->close();
		} else {
			$errors[] = 'Failed to move uploaded file.';
		}
	}
}

// Common header with CSS
function render_header($title = 'My Documents') {
	echo '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . '</title>';
	echo '<style>
		* { margin: 0; padding: 0; box-sizing: border-box; }
		body { font-family: "Segoe UI", Tahoma, Geneva, Verdana, sans-serif; background: #f5f5f5; color: #333; line-height: 1.6; }
		.container { max-width: 1200px; margin: 0 auto; padding: 0 20px; }
		.navbar { background: #2c3e50; color: white; padding: 1rem 0; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
		.navbar .container { display: flex; justify-content: space-between; align-items: center; }
		.navbar h1 { font-size: 1.5rem; font-weight: 300; }
		.navbar-nav { display: flex; gap: 1rem; }
		.navbar-nav a { color: white; text-decoration: none; padding: 0.5rem 1rem; border-radius: 4px; transition: background 0.3s; }
		.navbar-nav a:hover { background: rgba(255,255,255,0.1); }
		.main-content { padding: 2rem 0; }
		.card { background: white; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); padding: 2rem; margin-bottom: 2rem; }
		.btn { display: inline-block; padding: 0.75rem 1.5rem; background: #3498db; color: white; text-decoration: none; border-radius: 4px; border: none; cursor: pointer; font-size: 1rem; transition: background 0.3s; }
		.btn:hover { background: #2980b9; }
		.btn-secondary { background: #95a5a6; }
		.btn-secondary:hover { background: #7f8c8d; }
		.btn-success { background: #27ae60; }
		.btn-success:hover { background: #229954; }
		.btn-danger { background: #e74c3c; }
		.btn-danger:hover { background: #c0392b; }
		.form-group { margin-bottom: 1rem; }
		.form-group label { display: block; margin-bottom: 0.5rem; font-weight: 500; }
		.form-control { width: 100%; padding: 0.75rem; border: 1px solid #ddd; border-radius: 4px; font-size: 1rem; }
		.form-control:focus { outline: none; border-color: #3498db; box-shadow: 0 0 0 2px rgba(52,152,219,0.2); }
		.alert { padding: 1rem; border-radius: 4px; margin-bottom: 1rem; }
		.alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
		.alert-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
		.table { width: 100%; border-collapse: collapse; margin-top: 1rem; }
		.table th, .table td { padding: 0.75rem; text-align: left; border-bottom: 1px solid #ddd; }
		.table th { background: #f8f9fa; font-weight: 600; }
		.table tr:hover { background: #f8f9fa; }
		.text-center { text-align: center; }
		.mb-3 { margin-bottom: 1rem; }
		.mt-3 { margin-top: 1rem; }
		.d-flex { display: flex; }
		.justify-content-between { justify-content: space-between; }
		.align-items-center { align-items: center; }
		@media (max-width: 768px) {
			.navbar .container { flex-direction: column; gap: 1rem; }
			.navbar-nav { flex-wrap: wrap; justify-content: center; }
			.table { font-size: 0.9rem; }
			.table th, .table td { padding: 0.5rem; }
		}
	</style>';
	echo '</head><body>';
	if (is_logged_in()) {
		echo '<nav class="navbar"><div class="container">'
			. '<h1>📁 Document Organizer</h1>'
			. '<div class="navbar-nav">'
			. '<span style="color: #ecf0f1;">Welcome, ' . h($_SESSION['user_name'] ?? '') . '</span>'
			. '<a href="?page=dashboard">🏠 Dashboard</a>'
			. '<a href="?page=upload">📤 Upload</a>'
			. '<a href="?page=search">🔍 Search</a>'
			. '<a href="?page=logout">🚪 Logout</a>'
			. '</div></div></nav>';
	} else {
		echo '<nav class="navbar"><div class="container">'
			. '<h1>📁 Document Organizer</h1>'
			. '<div class="navbar-nav">'
			. '<a href="?page=home">Home</a>'
			. '<a href="?page=login">Login</a>'
			. '<a href="?page=signup">Sign up</a>'
			. '</div></div></nav>';
	}
	echo '<div class="main-content"><div class="container">';
}
function render_footer() {
	echo '</div></div><footer style="background: #2c3e50; color: white; text-align: center; padding: 1rem; margin-top: 2rem;">'
		. '<small>© 2024 Simple PHP Document Organizer</small>'
		. '</footer></body></html>';
}

// Views
if ($page === 'home') {
	render_header('Welcome');
	echo '<div class="card">'
		. '<h2 style="margin-bottom: 1rem; color: #2c3e50;">Organize Your Documents Easily</h2>'
		. '<p class="mb-3">Securely store, categorize, and find your personal documents from anywhere. Simple, fast, and private.</p>'
		. '<ul style="margin-left: 1rem; margin-bottom: 1rem;">'
			. '<li>🔐 Sign up and login securely</li>'
			. '<li>📤 Upload and manage your files</li>'
			. '<li>🏷️ Add categories and tags</li>'
			. '<li>🔍 Search your files quickly</li>'
			. '<li>📥 Download anytime</li>'
		. '</ul>'
		. '<div class="d-flex" style="gap: 0.5rem;">'
			. '<a class="btn btn-success" href="?page=signup">Get Started</a>'
			. '<a class="btn btn-secondary" href="?page=login">I have an account</a>'
		. '</div>'
		. '</div>';
	render_footer();
	exit();
}

if ($page === 'signup') {
	render_header('Sign Up');
	echo '<div class="card">';
	if ($errors) { echo '<div class="alert alert-danger">'; foreach ($errors as $e) { echo '<div>' . h($e) . '</div>'; } echo '</div>'; }
	echo '<h2 style="margin-bottom: 1.5rem; color: #2c3e50;">Create Account</h2>';
	echo '<form method="post" action="?page=signup">'
		. '<div class="form-group"><label>Full Name</label><input type="text" name="name" class="form-control" value="' . h($_POST['name'] ?? '') . '" required></div>'
		. '<div class="form-group"><label>Email Address</label><input type="email" name="email" class="form-control" value="' . h($_POST['email'] ?? '') . '" required></div>'
		. '<div class="form-group"><label>Password</label><input type="password" name="password" class="form-control" required></div>'
		. '<div class="form-group"><label>Confirm Password</label><input type="password" name="confirm" class="form-control" required></div>'
		. '<div class="form-group"><button type="submit" class="btn btn-success">Create Account</button></div>'
		. '</form>'
		. '<div class="text-center mt-3">Already have an account? <a href="?page=login" class="btn btn-secondary">Login</a></div>';
	echo '</div>';
	render_footer();
	exit();
}

if ($page === 'login') {
	render_header('Login');
	echo '<div class="card">';
	if ($notice) { echo '<div class="alert alert-success">' . h($notice) . '</div>'; }
	if ($errors) { echo '<div class="alert alert-danger">'; foreach ($errors as $e) { echo '<div>' . h($e) . '</div>'; } echo '</div>'; }
	echo '<h2 style="margin-bottom: 1.5rem; color: #2c3e50;">Welcome Back</h2>';
	echo '<form method="post" action="?page=login">'
		. '<div class="form-group"><label>Email Address</label><input type="email" name="email" class="form-control" value="' . h($_POST['email'] ?? '') . '" required></div>'
		. '<div class="form-group"><label>Password</label><input type="password" name="password" class="form-control" required></div>'
		. '<div class="form-group"><button type="submit" class="btn btn-success">Login</button></div>'
		. '</form>'
		. '<div class="text-center mt-3">No account? <a href="?page=signup" class="btn btn-secondary">Sign up</a></div>';
	echo '</div>';
	render_footer();
	exit();
}

if ($page === 'upload') {
	require_login();
	render_header('Upload Document');
	echo '<div class="card">';
	if ($errors) { echo '<div class="alert alert-danger">'; foreach ($errors as $e) { echo '<div>' . h($e) . '</div>'; } echo '</div>'; }
	echo '<h2 style="margin-bottom: 1.5rem; color: #2c3e50;">Upload New Document</h2>';
	echo '<form method="post" action="?page=upload" enctype="multipart/form-data">'
		. '<div class="form-group"><label>Document Title</label><input type="text" name="title" class="form-control" value="' . h($_POST['title'] ?? '') . '" required></div>'
		. '<div class="form-group"><label>Category</label><input type="text" name="category" class="form-control" value="' . h($_POST['category'] ?? '') . '" placeholder="e.g., Work, Personal, Study"></div>'
		. '<div class="form-group"><label>Tags (comma separated)</label><input type="text" name="tags" class="form-control" value="' . h($_POST['tags'] ?? '') . '" placeholder="e.g., important, draft, final"></div>'
		. '<div class="form-group"><label>Select File</label><input type="file" name="file" class="form-control" required></div>'
		. '<div class="form-group"><button type="submit" class="btn btn-success">📤 Upload Document</button></div>'
		. '</form>';
	echo '</div>';
	render_footer();
	exit();
}

if ($page === 'search') {
	require_login();
	$q = trim($_GET['q'] ?? '');
	$category = trim($_GET['category'] ?? '');
	$tag = trim($_GET['tag'] ?? '');
	$uid = current_user_id();
	$sql = 'SELECT id, title, category, tags, original_name, created_at FROM documents WHERE user_id = ?';
	$params = [$uid];
	$types = 'i';
	if ($q !== '') { $sql .= ' AND (title LIKE ? OR original_name LIKE ?)'; $like = '%' . $q . '%'; $params[] = $like; $params[] = $like; $types .= 'ss'; }
	if ($category !== '') { $sql .= ' AND category = ?'; $params[] = $category; $types .= 's'; }
	if ($tag !== '') { $sql .= ' AND tags LIKE ?'; $params[] = '%' . $tag . '%'; $types .= 's'; }
	$sql .= ' ORDER BY created_at DESC';
	$stmt = $mysqli->prepare($sql);
	$stmt->bind_param($types, ...$params);
	$stmt->execute();
	$res = $stmt->get_result();
	$docs = $res->fetch_all(MYSQLI_ASSOC);
	$stmt->close();
	render_header('Search Documents');
	echo '<div class="card">';
	echo '<h2 style="margin-bottom: 1.5rem; color: #2c3e50;">Search Your Documents</h2>';
	echo '<form method="get" action="" class="mb-3">'
		. '<input type="hidden" name="page" value="search">'
		. '<div class="form-group"><label>Search Query</label><input type="text" name="q" class="form-control" value="' . h($q) . '" placeholder="Search by title or filename"></div>'
		. '<div class="form-group"><label>Category</label><input type="text" name="category" class="form-control" value="' . h($category) . '" placeholder="Filter by category"></div>'
		. '<div class="form-group"><label>Tag</label><input type="text" name="tag" class="form-control" value="' . h($tag) . '" placeholder="Filter by tag"></div>'
		. '<div class="form-group"><button type="submit" class="btn btn-success">🔍 Search</button></div>'
		. '</form>';
	if ($docs) {
		echo '<div class="card">';
		echo '<h3 style="margin-bottom: 1rem; color: #2c3e50;">Search Results (' . count($docs) . ' documents)</h3>';
		echo '<table class="table">'
			. '<thead><tr><th>Title</th><th>Category</th><th>Tags</th><th>File</th><th>Created</th><th>Actions</th></tr></thead><tbody>';
		foreach ($docs as $d) {
			echo '<tr>'
				. '<td><strong>' . h($d['title']) . '</strong></td>'
				. '<td>' . h($d['category']) . '</td>'
				. '<td>' . h($d['tags']) . '</td>'
				. '<td>' . h($d['original_name']) . '</td>'
				. '<td>' . h($d['created_at']) . '</td>'
				. '<td>'
					. '<a href="?page=download&id=' . (int)$d['id'] . '" class="btn btn-secondary">📥 Download</a> '
					. '<a href="?page=delete&id=' . (int)$d['id'] . '" class="btn btn-danger" onclick="return confirm(\'Delete this document?\');">🗑️ Delete</a>'
				. '</td>'
				. '</tr>';
		}
		echo '</tbody></table></div>';
	} else {
		echo '<div class="alert alert-danger">No documents found matching your criteria.</div>';
	}
	echo '</div>';
	render_footer();
	exit();
}

// Dashboard (default)
require_login();
$userId = current_user_id();
$stmt = $mysqli->prepare('SELECT id, title, category, tags, original_name, created_at FROM documents WHERE user_id = ? ORDER BY created_at DESC LIMIT 10');
$stmt->bind_param('i', $userId);
$stmt->execute();
$result = $stmt->get_result();
$docs = $result->fetch_all(MYSQLI_ASSOC);
$stmt->close();

render_header('Dashboard');
if ($notice) { echo '<div class="alert alert-success">' . h($notice) . '</div>'; }
echo '<div class="card">';
echo '<div class="d-flex justify-content-between align-items-center mb-3">';
echo '<h2 style="color: #2c3e50;">Your Recent Documents</h2>';
echo '<a href="?page=upload" class="btn btn-success">📤 Upload New Document</a>';
echo '</div>';
if (!$docs) {
	echo '<div class="text-center" style="padding: 3rem; color: #7f8c8d;">'
		. '<h3>No documents yet</h3>'
		. '<p>Start by uploading your first document!</p>'
		. '</div>';
} else {
	echo '<table class="table">'
		. '<thead><tr><th>Title</th><th>Category</th><th>Tags</th><th>File</th><th>Created</th><th>Actions</th></tr></thead><tbody>';
	foreach ($docs as $d) {
		echo '<tr>'
			. '<td><strong>' . h($d['title']) . '</strong></td>'
			. '<td>' . h($d['category']) . '</td>'
			. '<td>' . h($d['tags']) . '</td>'
			. '<td>' . h($d['original_name']) . '</td>'
			. '<td>' . h($d['created_at']) . '</td>'
			. '<td>'
				. '<a href="?page=download&id=' . (int)$d['id'] . '" class="btn btn-secondary">📥 Download</a> '
				. '<a href="?page=delete&id=' . (int)$d['id'] . '" class="btn btn-danger" onclick="return confirm(\'Delete this document?\');">🗑️ Delete</a>'
			. '</td>'
			. '</tr>';
	}
	echo '</tbody></table>';
}
echo '</div>';
render_footer();
?>


