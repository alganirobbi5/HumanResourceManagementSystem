<?php

require_once __DIR__ . '/../common/Auth.php';

Auth::logout();
header("Location:../../index.php?");
exit;
