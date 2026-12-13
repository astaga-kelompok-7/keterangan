<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit('Jalankan hanya melalui terminal: php setup.php');}
require_once __DIR__.'/bootstrap.php';
function readValue(string $prompt):string{echo $prompt;return trim((string)fgets(STDIN));}
echo "=== SETUP TAHU KRIUK ===\n";
foreach(['admin'=>'Admin perusahaan','courier'=>'Kurir'] as $role=>$label){echo "\n$label\n";$email=strtolower(readValue('Email: '));$name=readValue('Nama: ');$password=readValue('Password (min 8 karakter): ');if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($name)<2||strlen($password)<8){echo "Data tidak valid, ulangi setup.\n";exit(1);}if(one('SELECT id FROM users WHERE email=?',[$email])){echo "Email sudah terdaftar, dilewati (tidak diubah).\n";continue;}q('INSERT INTO users(name,email,password_hash,role) VALUES (?,?,?,?)',[$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);echo "Akun $role dibuat.\n";}
echo "\nSelesai. Jalankan: php -S localhost:8000 router.php\n";
