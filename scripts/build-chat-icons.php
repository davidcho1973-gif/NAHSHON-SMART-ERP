<?php

// Draw the code-native chat mark at high resolution, then downsample for PWA icons.
$root = dirname(__DIR__).'/public/images';
$size = 1024;
$image = imagecreatetruecolor($size, $size);
for ($y = 0; $y < $size; $y++) {
    $t = $y / ($size - 1);
    $color = imagecolorallocate($image, (int) (83 - 25 * $t), (int) (105 - 32 * $t), (int) (247 - 17 * $t));
    imageline($image, 0, $y, $size, $y, $color);
}
$white = imagecolorallocate($image, 255, 255, 255);
$purple = imagecolorallocate($image, 74, 92, 240);
imagefilledellipse($image, 512, 478, 618, 470, $white);
imagefilledpolygon($image, [300, 605, 296, 760, 454, 680], $white);
foreach ([370, 512, 654] as $x) {
    imagefilledellipse($image, $x, 481, 64, 64, $purple);
}
foreach (['chat-icon-192.png' => 192, 'chat-icon-512.png' => 512, 'chat-icon-maskable-512.png' => 512, 'chat-apple-touch.png' => 180] as $filename => $pixels) {
    $out = imagecreatetruecolor($pixels, $pixels);
    imagecopyresampled($out, $image, 0, 0, 0, 0, $pixels, $pixels, $size, $size);
    imagepng($out, "$root/$filename");
    unset($out);
}
$badge = imagecreatetruecolor(96, 96);
imagealphablending($badge, false);
imagesavealpha($badge, true);
imagefill($badge, 0, 0, imagecolorallocatealpha($badge, 0, 0, 0, 127));
$solid = imagecolorallocatealpha($badge, 255, 255, 255, 0);
imagefilledellipse($badge, 48, 44, 72, 55, $solid);
imagefilledpolygon($badge, [20, 56, 18, 82, 45, 68], $solid);
imagepng($badge, "$root/chat-badge.png");
unset($badge, $image);
