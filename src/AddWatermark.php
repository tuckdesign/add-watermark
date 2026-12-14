<?php

namespace tuckdesign;

use setasign\Fpdi\PdfParser\PdfParserException;

class AddWatermark
{
    /**
     * Images with more pixels than this are refused before they are decoded,
     * so a small file that claims huge dimensions can't exhaust memory.
     */
    const MAX_IMAGE_PIXELS = 50000000;

    private $file = null;
    private $outfile = null;
    private $text = '';
    private $x = 0;
    private $y = 0;
    private $angle = 0;
    private $red = 192;
    private $green = 192;
    private $blue = 192;
    private $fontName = '';
    private $fontSize = 20;

    /**
     * @param string $file full path to pdf/image
     * @param string $text text of watermark
     * @param int $x x coordinate (if negative will be calculated from right side)
     * @param int $y y coordinate (if negative will be calculated from bottom)
     * @param int $fontSize font size
     * @param int $angle angle of watermark
     * @param string $type 'pdf' or 'img', if left empty will be detected from extension
     * @param array $color array for color in format [red, green, blue]
     *
     * @return void
     *
     * @throws \tuckdesign\AddWatermarkException
     *
     */
    public function __construct(string $file, string $text, int $x = 0, int $y = 0, int $fontSize = 20, int $angle = 0, string $type = null, array $color = null, string $fontName = 'FreeSerif')
    {
        $this->file = $file;
        $this->outfile = null;
        $this->fontName = $fontName;
        if ($color) {
            $this->red = $color[0];
            $this->green = $color[1];
            $this->blue = $color[2];
        }
        if (!is_readable($this->file)) {
            throw new AddWatermarkException('File '.$this->file.' is not readable');
        }
        $this->text = $text;
        $this->x = $x;
        $this->y = $y;
        $this->fontSize = $fontSize;
        $this->angle = $angle;
        if (!$type) {
            if (strtolower(pathinfo($this->file, PATHINFO_EXTENSION)) == 'pdf') {
                $type = 'pdf';
            } else {
                $type = 'img';
            }
        }
        switch ($type) {
            case 'pdf':
                $this->addWatermarkPDF($this->file);
                break;
            case 'img':
                $this->whatermarkIMG();
                break;
            default:
                $this->outfile = null;
                break;
        }
    }

    /**
     * @return string|null filename of new pdf/image with watermark
     */
    public function getOutputFile()
    {
        return $this->outfile;
    }

    /**
     * @param string $source PDF to read: the original file, or a repaired copy of it
     * @param bool $afterRepair true when $source is already a repaired copy
     *
     * @throws \tuckdesign\AddWatermarkException
     */
    private function addWatermarkPDF(string $source, bool $afterRepair = false)
    {
        try {
            $pdf = new \Mpdf\Mpdf();
            $pages_count = $pdf->setSourceFile($source);
            if ($pages_count < 1) {
                throw new AddWatermarkException('PDF '.$this->file.' has no pages');
            }
            for ($i = 1; $i <= $pages_count; $i++) {
                $pdf->AddPage();
                $tplIdx = $pdf->importPage($i);
                $size = $pdf->getTemplateSize($tplIdx);
                $pdf->useTemplate($tplIdx, 0, 0, $size['width'], $size['height'], true);
                $pdf->SetFont($this->fontName, 'B', $this->fontSize);
                $pdf->SetTextColor($this->red, $this->green, $this->blue);
                $x = $this->x;
                $y = $this->y;
                if ($x < 0) {
                    $x = $size['width'] + $x;
                }
                if ($y < 0) {
                    $y = $size['height'] + $y;
                }
                $this->oneWatermarkPDF($pdf, $x, $y);
                $pdf->SetXY(25, 25);
            }
            $outfile = $this->tempFileName('pdf');
            $pdf->Output($outfile, \Mpdf\Output\Destination::FILE);
            $this->outfile = $outfile;
        } catch (PdfParserException $e) {
            if ($afterRepair) {
                throw new AddWatermarkException('PDF '.$this->file.' could not be read: '.$e->getMessage(), 0, $e);
            }
            // The free FPDI parser can't read this file: let Ghostscript write a fixed copy and use that.
            $repaired = $this->repairPDF($source);
            try {
                $this->addWatermarkPDF($repaired, true);
            } finally {
                @unlink($repaired);
            }
        } catch (AddWatermarkException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AddWatermarkException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Lets Ghostscript write a readable copy of a PDF that the free FPDI parser can't read.
     * The source file itself is never changed.
     *
     * @param string $source
     *
     * @return string path of the repaired copy; the caller deletes it
     *
     * @throws \tuckdesign\AddWatermarkException
     */
    private function repairPDF(string $source)
    {
        $repaired = tempnam(sys_get_temp_dir(), 'pdffix_');
        if ($repaired === false) {
            throw new AddWatermarkException('Could not create a temporary file to repair '.$this->file);
        }
        // -dCompatibilityLevel=1.4 makes Ghostscript write a plain cross-reference table: newer
        // versions otherwise write a compressed one, which the free FPDI parser can't read either.
        // -f makes sure the source is read as a file name, even if it starts with "-" or "@".
        $command = 'gs -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=pdfwrite -dPDFSETTINGS=/prepress -dCompatibilityLevel=1.4'
            .' -sOutputFile='.escapeshellarg($repaired).' -f '.escapeshellarg($source).' 2>&1';
        $output = [];
        $exitCode = 1;
        exec($command, $output, $exitCode);
        clearstatcache(true, $repaired);
        // When Ghostscript finds no pages at all it still exits with 0 and writes a blank page.
        $noPages = stripos(implode("\n", $output), 'No pages will be processed') !== false;
        if ($exitCode !== 0 || $noPages || !is_file($repaired) || filesize($repaired) == 0) {
            @unlink($repaired);
            throw new AddWatermarkException('PDF '.$this->file.' could not be repaired');
        }
        return $repaired;
    }

    private function oneWatermarkPDF($pdf, $x, $y)
    {
        $angle = $this->angle * M_PI / 180;
        $c = cos($angle);
        $s = sin($angle);
        $cx = $x * 1;
        $cy = (300 - $y) * 1;
        $pdf->_out(sprintf('q %.5F %.5F %.5F %.5F %.2F %.2F cm 1 0 0 1 %.2F %.2F cm', $c, $s, -$s, $c, $cx, $cy, -$cx, -$cy));
        $pdf->Text($x, $y, $this->text);
        $pdf->_out('Q');
    }

    private function whatermarkIMG()
    {
        $mpdfConfig = new \Mpdf\Config\ConfigVariables();
        $mpdfDefaults = $mpdfConfig->getDefaults();
        $fontFileFinder = new \Mpdf\Fonts\FontFileFinder($mpdfDefaults['fontDir']);
        try {
            $fontFile = $fontFileFinder->findFontFile($this->fontName . 'Bold.ttf');
        } catch (\Mpdf\MpdfException $e) {
            try {
                $fontFile = $fontFileFinder->findFontFile($this->fontName . '.ttf');
            } catch (\Mpdf\MpdfException $e) {
                throw new AddWatermarkException($e->getMessage());
            }
        }
        try {
            $imageSize = getimagesize($this->file);
            if (!$imageSize) {
                throw new AddWatermarkException("Could not find image type for ".$this->file);
            }
            list($width, $height, $type) = $imageSize;
            if ($width * $height > self::MAX_IMAGE_PIXELS) {
                throw new AddWatermarkException('Image '.$this->file.' is too large ('.$width.'x'.$height.' pixels)');
            }
            $scale = \Mpdf\Mpdf::SCALE;
            $x = $this->x * $scale;
            $y = $this->y * $scale;
            if ($x < 0) {
                $x = $width + $x;
            }
            if ($y < 0) {
                $y = $height + $y;
            }
            $imageType = '';
            switch ($type) {
                case IMAGETYPE_AVIF:
                    $imageType = 'avif';
                    break;
                case IMAGETYPE_BMP:
                    $imageType = 'bmp';
                    break;
                case IMAGETYPE_GIF:
                    $imageType = 'gif';
                    break;
                case IMAGETYPE_JPEG:
                    $imageType = 'jpeg';
                    break;
                case IMAGETYPE_PNG:
                    $imageType = 'png';
                    break;
                case IMAGETYPE_WBMP:
                    $imageType = 'wbmp';
                    break;
                case IMAGETYPE_WEBP:
                    $imageType = 'webp';
                    break;
                default:
                    throw new AddWatermarkException("Could not find image type for ".$this->file);;
                    break;
            }
            $createImage = 'imagecreatefrom' . $imageType;
            $saveImage = 'image' . $imageType;
            if (!function_exists($createImage) || !function_exists($saveImage)) {
                throw new AddWatermarkException("Could not find image type for ".$this->file);;
            }
            $targetLayer = $createImage($this->file);
            if (!$targetLayer) {
                throw new AddWatermarkException("Could not read image ".$this->file);
            }
            $newImage = imagecreatetruecolor($width, $height);
            imagecopyresampled($newImage, $targetLayer, 0, 0, 0, 0, $width, $height, $width, $height);
            $watermarkColor = imagecolorallocate($newImage, $this->red, $this->green, $this->blue);
            imagettftext($newImage, $this->fontSize, $this->angle, $x, $y, $watermarkColor, $fontFile, $this->text);
            $outfile = $this->tempFileName($imageType);
            $saveImage($newImage, $outfile);
            $this->outfile = $outfile;
        } catch (AddWatermarkException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AddWatermarkException($e->getMessage(), 0, $e);
        }
    }

    /**
     * A new, unpredictable file name in the temp folder. Nothing from the input
     * file name ends up in it.
     *
     * @param string $ext extension of the new file
     *
     * @return string
     */
    private function tempFileName(string $ext)
    {
        return sys_get_temp_dir().'/'.bin2hex(random_bytes(16)).'.'.$ext;
    }
}
