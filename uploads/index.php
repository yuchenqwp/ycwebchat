<?php
// 防止直接浏览 uploads 目录（目录索引防护）。
// 图片由 chat.php 通过 <img src="uploads/xxx.jpg"> 正常引用，不受影响。
http_response_code(403);
echo '禁止直接访问';
