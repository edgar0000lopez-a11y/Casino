<?php
/**
 * api.php — NOCROP (no recorta). Guarda el archivo original.
 * - Si hay EXIF (JPEG) y GD+EXIF disponibles, corrige orientación y vuelve a guardar en JPG.
 * - Si no hay GD, mueve el archivo tal cual.
 * - Siempre responde JSON.
 */
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

$ADMIN_KEY = "CLAVE-SUPER-SECRETA";
$BASE = __DIR__;
$UPLOAD_DIR = $BASE . DIRECTORY_SEPARATOR . "uploads";
$DATA_DIR = $BASE . DIRECTORY_SEPARATOR . "data";
$DB_PATH = $DATA_DIR . DIRECTORY_SEPARATOR . "gallery.db";

if (!file_exists($UPLOAD_DIR)) mkdir($UPLOAD_DIR, 0777, true);
if (!file_exists($DATA_DIR)) mkdir($DATA_DIR, 0777, true);

try {
  $pdo = new PDO("sqlite:" . $DB_PATH);
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->exec("CREATE TABLE IF NOT EXISTS images (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    filename TEXT NOT NULL,
    title TEXT,
    order_index INTEGER DEFAULT 0,
    active INTEGER DEFAULT 1,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
  )");
} catch (Exception $e) { http_response_code(500); echo json_encode(["ok"=>false, "error"=>"DB error: ".$e->getMessage()]); exit; }

function json_ok($data){ echo json_encode($data); exit; }
function require_admin(){
  global $ADMIN_KEY;
  $pass = $_POST['password'] ?? $_GET['password'] ?? "";
  if ($pass !== $ADMIN_KEY){ echo json_encode(["ok"=>false, "error"=>"Clave incorrecta"]); exit; }
}
function abs_url($rel){
  $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
  $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $base = rtrim(dirname($_SERVER['SCRIPT_NAME']), "/");
  if ($base === "") $base = "/";
  return $scheme . "://" . $host . $base . "/" . ltrim($rel, "/");
}

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? "list";

if ($method === "GET" && $action === "list"){
  $stmt = $pdo->query("SELECT id, filename, title, order_index, active, created_at FROM images WHERE active = 1 ORDER BY order_index ASC, created_at ASC");
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$r){ $r["url"] = abs_url("uploads/" . $r["filename"]); }
  json_ok($rows);
}

if ($method === "GET" && $action === "admin_list"){
  $stmt = $pdo->query("SELECT id, filename, title, order_index, active, created_at FROM images ORDER BY order_index ASC, created_at ASC");
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  foreach ($rows as &$r){ $r["url"] = abs_url("uploads/" . $r["filename"]); }
  json_ok($rows);
}

if ($method === "POST" && $action === "upload"){
  require_admin();
  if (!isset($_FILES['image'])) { echo json_encode(["ok"=>false, "error"=>"No se recibió ningún archivo (image)."]); exit; }
  $err = $_FILES['image']['error'];
  if ($err !== UPLOAD_ERR_OK){
    $map = [
      UPLOAD_ERR_INI_SIZE   => "El archivo excede upload_max_filesize en php.ini.",
      UPLOAD_ERR_FORM_SIZE  => "El archivo excede MAX_FILE_SIZE del formulario.",
      UPLOAD_ERR_PARTIAL    => "Archivo subido parcialmente.",
      UPLOAD_ERR_NO_FILE    => "No se subió archivo.",
      UPLOAD_ERR_NO_TMP_DIR => "Falta carpeta temporal.",
      UPLOAD_ERR_CANT_WRITE => "No se pudo escribir en disco (permisos).",
      UPLOAD_ERR_EXTENSION  => "Una extensión de PHP detuvo la subida."
    ];
    $msg = $map[$err] ?? ("Error desconocido de subida (código $err).");
    echo json_encode(["ok"=>false, "error"=>$msg]); exit;
  }

  $title = trim($_POST['title'] ?? "");
  $tmp = $_FILES['image']['tmp_name'];
  $orig = $_FILES['image']['name'];
  $ext  = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
  if (!in_array($ext, ["jpg","jpeg","png","webp"])) { echo json_encode(["ok"=>false, "error"=>"Formato no permitido"]); exit; }

  $basename = uniqid("img_", true);
  $dest = $UPLOAD_DIR . DIRECTORY_SEPARATOR . $basename . "." . $ext;

  $gd = extension_loaded('gd');
  $exifAvail = function_exists('exif_read_data');
  $processed = false;

  if ($gd && $exifAvail && in_array($ext, ["jpg","jpeg"])) {
    // Corrige orientación de JPEG si aplica (sin cambiar tamaño)
    $img = @imagecreatefromjpeg($tmp);
    if ($img){
      $exif = @exif_read_data($tmp);
      if ($exif && isset($exif['Orientation'])){
        $o = (int)$exif['Orientation'];
        if ($o === 3) $img = imagerotate($img, 180, 0);
        if ($o === 6) $img = imagerotate($img, -90, 0);
        if ($o === 8) $img = imagerotate($img, 90, 0);
      }
      if (@imagejpeg($img, $dest, 90)) $processed = true;
      imagedestroy($img);
    }
  }

  if (!$processed){
    // Guardar como llegó (sin recortar/redimensionar)
    if (!@move_uploaded_file($tmp, $dest)){
      echo json_encode(["ok"=>false, "error"=>"No se pudo guardar el archivo"]); exit;
    }
  }

  $max = (int) $pdo->query("SELECT COALESCE(MAX(order_index), 0) FROM images")->fetchColumn();
  $stmt = $pdo->prepare("INSERT INTO images (filename, title, order_index, active) VALUES (?, ?, ?, 1)");
  $stmt->execute([basename($dest), $title, $max + 1]);
  echo json_encode(["ok"=>true]); exit;
}

if ($method === "POST" && $action === "delete"){
  require_admin();
  $id = (int)($_POST['id'] ?? 0);
  $stmt = $pdo->prepare("SELECT filename FROM images WHERE id = ?");
  $stmt->execute([$id]);
  $f = $stmt->fetchColumn();
  if ($f){ @unlink($UPLOAD_DIR . DIRECTORY_SEPARATOR . $f); $pdo->prepare("DELETE FROM images WHERE id = ?")->execute([$id]); }
  echo json_encode(["ok"=>true]); exit;
}

if ($method === "POST" && $action === "toggle"){
  require_admin();
  $id = (int)($_POST['id'] ?? 0);
  $row = $pdo->query("SELECT active FROM images WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
  if ($row){ $new = $row['active'] ? 0 : 1; $pdo->prepare("UPDATE images SET active = ? WHERE id = ?")->execute([$new, $id]); }
  echo json_encode(["ok"=>true]); exit;
}

if ($method === "POST" && ($action === "up" || $action === "down")){
  require_admin();
  $id = (int)($_POST['id'] ?? 0);
  $stmt = $pdo->prepare("SELECT id, order_index FROM images WHERE id = ?");
  $stmt->execute([$id]);
  $cur = $stmt->fetch(PDO::FETCH_ASSOC);
  if (!$cur){ echo json_encode(["ok"=>false, "error"=>"No existe"]); exit; }
  if ($action === "up"){
    $stmt = $pdo->prepare("SELECT id, order_index FROM images WHERE order_index < ? ORDER BY order_index DESC LIMIT 1");
    $stmt->execute([$cur['order_index']]);
  } else {
    $stmt = $pdo->prepare("SELECT id, order_index FROM images WHERE order_index > ? ORDER BY order_index ASC LIMIT 1");
    $stmt->execute([$cur['order_index']]);
  }
  $other = $stmt->fetch(PDO::FETCH_ASSOC);
  if ($other){
    $pdo->beginTransaction();
    $pdo->prepare("UPDATE images SET order_index = ? WHERE id = ?")->execute([$other['order_index'], $cur['id']]);
    $pdo->prepare("UPDATE images SET order_index = ? WHERE id = ?")->execute([$cur['order_index'], $other['id']]);
    $pdo->commit();
  }
  echo json_encode(["ok"=>true]); exit;
}

echo json_encode(["ok"=>false, "error"=>"Acción no válida"]);
