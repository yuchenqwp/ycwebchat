<?php
// 防止目录被直接浏览
http_response_code(403);
exit('Forbidden');
