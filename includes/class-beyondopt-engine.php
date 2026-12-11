<?php
/**
 * Image engine: processes ONE file and leaves the results in temporary files.
 *
 * It never touches the original file and knows nothing about backups: BeyondOpt_Optimizer
 * decides that. Uses Imagick when available (better quality, keeps the color profile), else GD.
 *
 * @package BeyondOptimization
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BeyondOpt_Engine {

	/** Minimum saving to replace a JPG/PNG that was not resized (avoids recompressing for 1%). */
	const MIN_SAVING = 0.05;

	/** Pixel limit: larger images are skipped so they cannot exhaust memory (decompression bomb). */
	const MAX_PIXELS = 50000000;

	/** Source image already open and prepared, to build the WebP of every size without reading it again. */
	private static $source = array( 'file' => '', 'img' => null );

	/**
	 * Available library: 'imagick', 'gd' or ''.
	 */
	public static function library() {
		static $lib = null;
		if ( null !== $lib ) {
			return $lib;
		}
		$lib = '';
		if ( extension_loaded( 'imagick' ) && class_exists( 'Imagick' ) ) {
			try {
				$formats = Imagick::queryFormats();
				if ( in_array( 'JPEG', $formats, true ) && in_array( 'PNG', $formats, true ) ) {
					$lib = 'imagick';
				}
			} catch ( Exception $e ) {
				$lib = '';
			}
		}
		if ( '' === $lib && function_exists( 'imagecreatefromjpeg' ) && function_exists( 'imagecreatefrompng' ) ) {
			$lib = 'gd';
		}
		return $lib;
	}

	/**
	 * Can the server write WebP?
	 */
	public static function supports_webp() {
		$lib = self::library();
		if ( 'imagick' === $lib ) {
			return in_array( 'WEBP', Imagick::queryFormats(), true );
		}
		if ( 'gd' === $lib ) {
			return function_exists( 'imagewebp' );
		}
		return false;
	}

	/**
	 * Processes one file.
	 *
	 * @param string $path JPG/PNG path.
	 * @param string $mime image/jpeg or image/png.
	 * @param array  $opt  quality, max_size, compress_original, webp, png_lossless and, optionally,
	 *                    from = [ file, w, h, crop ]: build this size's WebP from the original image
	 *                    instead of recompressing the already compressed JPG/PNG of that size.
	 *                    Only used when the original is not compressed.
	 * @return array {
	 *   ok, error, src_tmp (string|''), webp_tmp (string|''), width, height,
	 *   resized (bool: pixels were scaled down; the JPG/PNG only changes when src_tmp is set)
	 * }
	 */
	public static function process( $path, $mime, $opt ) {
		$out = array(
			'ok'       => false,
			'error'    => '',
			'src_tmp'  => '',
			'webp_tmp' => '',
			'width'    => 0,
			'height'   => 0,
			'resized'  => false,
		);

		if ( ! is_readable( $path ) ) {
			$out['error'] = __( 'The file cannot be read.', 'beyond-optimization' );
			return $out;
		}

		$lib = self::library();
		if ( '' === $lib ) {
			$out['error'] = __( 'The server has neither Imagick nor GD.', 'beyond-optimization' );
			return $out;
		}

		// Security: the actual content must be JPG or PNG (not just the extension).
		$check = self::verify( $path, $mime );
		if ( true !== $check ) {
			$out['error'] = $check;
			return $out;
		}
		if ( ! empty( $opt['from']['file'] ) && true !== self::verify( $opt['from']['file'], $mime ) ) {
			unset( $opt['from'] ); // Untrusted original: the WebP is built from the size's own file.
		}

		try {
			$from = ( ! empty( $opt['from']['file'] ) && empty( $opt['compress_original'] ) && ! empty( $opt['webp'] ) && is_readable( $opt['from']['file'] ) ) ? $opt['from'] : null;
			if ( 'imagick' === $lib ) {
				return $from ? self::webp_from_source_imagick( $path, $mime, $opt, $from, $out ) : self::process_imagick( $path, $mime, $opt, $out );
			}
			return $from ? self::webp_from_source_gd( $path, $mime, $opt, $from, $out ) : self::process_gd( $path, $mime, $opt, $out );
		} catch ( Throwable $e ) {
			foreach ( array( '.beyondopt-tmp', '.beyondopt-webp-tmp' ) as $suffix ) {
				if ( file_exists( $path . $suffix ) ) {
					@unlink( $path . $suffix );
				}
			}
			$out['ok']    = false;
			/* translators: %s: error message from the image library. */
			$out['error'] = sprintf( __( 'Processing error: %s', 'beyond-optimization' ), $e->getMessage() );
			return $out;
		}
	}

	/**
	 * New size keeping the aspect ratio, or null when no resizing is needed.
	 */
	public static function fit( $w, $h, $max ) {
		$max = (int) $max;
		if ( $max <= 0 || ( $w <= $max && $h <= $max ) ) {
			return null;
		}
		$ratio = min( $max / $w, $max / $h );
		return array( max( 1, (int) round( $w * $ratio ) ), max( 1, (int) round( $h * $ratio ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Imagick                                                             */
	/* ------------------------------------------------------------------ */

	private static function process_imagick( $path, $mime, $opt, $out ) {
		$im = self::imagick_read( $path, $mime );

		if ( $im->getNumberImages() > 1 ) {
			$im->clear();
			$out['error'] = __( 'Animated or multi-layer image: left as is.', 'beyond-optimization' );
			return $out;
		}

		self::imagick_prepare( $im );

		$w   = $im->getImageWidth();
		$h   = $im->getImageHeight();
		$fit = self::fit( $w, $h, $opt['max_size'] );
		if ( $fit ) {
			$im->resizeImage( $fit[0], $fit[1], Imagick::FILTER_LANCZOS, 1 );
			list( $w, $h )  = $fit;
			$out['resized'] = true;
		}
		$out['width']  = $w;
		$out['height'] = $h;

		$quality   = (int) $opt['quality'];
		$is_png    = ( 'image/png' === $mime );
		$orig_size = filesize( $path );

		// 1) The JPG/PNG in its own format: only when "compress the original" is on.
		//    By default the original is left alone and the resized pixels only go to the WebP.
		if ( ! empty( $opt['compress_original'] ) ) {
			$tmp = $path . '.beyondopt-tmp';
			$c   = clone $im;
			if ( $is_png ) {
				$c->setImageFormat( 'png' );
				$c->setOption( 'png:compression-level', '9' );
				$c->setOption( 'png:compression-filter', '5' );
				$c->setOption( 'png:compression-strategy', '1' );
			} else {
				$c->setImageFormat( 'jpeg' );
				$c->setImageCompression( Imagick::COMPRESSION_JPEG );
				$c->setImageCompressionQuality( $quality );
				$c->setInterlaceScheme( Imagick::INTERLACE_PLANE ); // Progressive JPG.
				$c->setSamplingFactors( array( '2x2', '1x1', '1x1' ) );
			}
			self::imagick_write( $c, $tmp );
			$c->clear();
			$out['src_tmp'] = self::keep_if_smaller( $tmp, $orig_size, $out['resized'] );
		}

		// 2) The WebP, from the same pixels (no double compression).
		if ( ! empty( $opt['webp'] ) && in_array( 'WEBP', Imagick::queryFormats(), true ) ) {
			$tmp = self::imagick_write_webp( clone $im, $path, $is_png, $opt );
			$ref             = $out['src_tmp'] ? filesize( $out['src_tmp'] ) : $orig_size;
			$out['webp_tmp'] = self::keep_if_smaller( $tmp, $ref, false, 0 );
		}

		$im->clear();
		$out['ok'] = true;
		return $out;
	}

	/**
	 * Checks that the file really is the image it claims to be and is not oversized.
	 *
	 * @return true|string true, or the reason it is not processed.
	 */
	public static function verify( $path, $mime ) {
		$info = @getimagesize( $path );
		$map  = array( 'image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG );
		if ( ! $info || ! isset( $map[ $mime ] ) || (int) $info[2] !== $map[ $mime ] ) {
			return 'image/png' === $mime
				? __( 'The file content is not a valid PNG: skipped.', 'beyond-optimization' )
				: __( 'The file content is not a valid JPG: skipped.', 'beyond-optimization' );
		}
		if ( (int) $info[0] * (int) $info[1] > self::MAX_PIXELS ) {
			return __( 'Image larger than 50 megapixels: left as is.', 'beyond-optimization' );
		}
		return true;
	}

	/**
	 * Reads the file as a blob with a forced format: ImageMagick neither guesses the type from the
	 * content nor interprets the path (mitigates ImageTragick and names with brackets or "format:").
	 */
	private static function imagick_read( $path, $mime ) {
		$blob = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $blob || '' === $blob ) {
			throw new Exception( __( 'The file could not be read.', 'beyond-optimization' ) );
		}
		$im = new Imagick();
		$im->setFormat( 'image/png' === $mime ? 'PNG' : 'JPEG' );
		$im->readImageBlob( $blob );
		$format = strtoupper( (string) $im->getImageFormat() );
		if ( ! in_array( $format, array( 'JPEG', 'JPG', 'PNG' ), true ) ) {
			$im->clear();
			/* translators: %s: image format reported by ImageMagick. */
			throw new Exception( sprintf( __( 'Unexpected format (%s).', 'beyond-optimization' ), $format ) );
		}
		return $im;
	}

	/**
	 * Writes through a file handle (the format was already set with setImageFormat).
	 */
	private static function imagick_write( Imagick $im, $tmp ) {
		// The output format is the one from setImageFormat; it is also set on the object, because
		// imagick_read left the read format there and writeImageFile would use it.
		$format = strtoupper( (string) $im->getImageFormat() );
		$im->setFormat( $format );
		$fh = fopen( $tmp, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $fh ) {
			throw new Exception( __( 'The temporary file could not be created.', 'beyond-optimization' ) );
		}
		$ok = $im->writeImageFile( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		// Check: the written file must be in the requested format.
		$expected = array( 'WEBP' => IMAGETYPE_WEBP, 'JPEG' => IMAGETYPE_JPEG, 'JPG' => IMAGETYPE_JPEG, 'PNG' => IMAGETYPE_PNG );
		$info     = @getimagesize( $tmp );
		if ( ! $ok || ! $info || ! isset( $expected[ $format ] ) || (int) $info[2] !== $expected[ $format ] ) {
			@unlink( $tmp );
			/* translators: %s: expected image format, e.g. WEBP. */
			throw new Exception( sprintf( __( 'The written image is not %s; it is discarded.', 'beyond-optimization' ), $format ) );
		}
	}

	/**
	 * Orientation, CMYK to sRGB and metadata stripped while keeping the color profile.
	 */
	private static function imagick_prepare( Imagick $im ) {
		self::imagick_orient( $im );

		if ( Imagick::COLORSPACE_CMYK === $im->getImageColorspace() ) {
			$im->transformImageColorspace( Imagick::COLORSPACE_SRGB );
		}

		$icc = array();
		try {
			$icc = $im->getImageProfiles( 'icc', true );
		} catch ( Exception $e ) {
			$icc = array();
		}
		$im->stripImage();
		if ( ! empty( $icc['icc'] ) ) {
			try {
				$im->profileImage( 'icc', $icc['icc'] );
			} catch ( Exception $e ) { // Damaged profile: carry on without it.
				unset( $e );
			}
		}
	}

	private static function imagick_write_webp( Imagick $wb, $path, $is_png, $opt ) {
		$tmp = $path . '.beyondopt-webp-tmp';
		$wb->setImageFormat( 'webp' );
		$wb->setImageCompressionQuality( (int) $opt['quality'] );
		$wb->setOption( 'webp:method', '6' ); // Maximum effort: same look, smaller file.
		if ( $is_png && ! empty( $opt['png_lossless'] ) ) {
			$wb->setOption( 'webp:lossless', 'true' );
		} else {
			$wb->setOption( 'webp:lossless', 'false' );
			$wb->setOption( 'webp:alpha-quality', '95' );
		}
		self::imagick_write( $wb, $tmp );
		$wb->clear();
		return $tmp;
	}

	/**
	 * WebP of one size built from the original image, cropped and resized the same way WordPress
	 * did it (image_resize_dimensions). Avoids compressing twice: in real-site tests, quality 75
	 * from the original came out about 7% lighter and closer to the source than 80 from the thumbnail.
	 */
	private static function webp_from_source_imagick( $path, $mime, $opt, $from, $out ) {
		if ( self::$source['file'] !== $from['file'] ) {
			self::flush();
			$src = self::imagick_read( $from['file'], $mime );
			if ( $src->getNumberImages() > 1 ) {
				$src->clear();
				$out['error'] = __( 'Animated or multi-layer image: left as is.', 'beyond-optimization' );
				return $out;
			}
			self::imagick_prepare( $src );
			self::$source = array( 'file' => $from['file'], 'img' => $src );
		}

		$im = clone self::$source['img'];
		list( $tw, $th ) = self::target_size( $im->getImageWidth(), $im->getImageHeight(), $from, $opt );

		$dims = self::crop_box( $im->getImageWidth(), $im->getImageHeight(), $from, $tw, $th );
		if ( $dims ) {
			$im->cropImage( $dims[2], $dims[3], $dims[0], $dims[1] );
			$im->setImagePage( 0, 0, 0, 0 );
		}
		if ( $im->getImageWidth() !== $tw || $im->getImageHeight() !== $th ) {
			$im->resizeImage( $tw, $th, Imagick::FILTER_LANCZOS, 1 );
		}

		$out['width']    = $tw;
		$out['height']   = $th;
		$out['resized']  = ( $tw !== (int) $from['w'] );
		$tmp             = self::imagick_write_webp( $im, $path, 'image/png' === $mime, $opt );
		$out['webp_tmp'] = self::keep_if_smaller( $tmp, filesize( $path ), false, 0 );
		$out['ok']       = true;
		return $out;
	}

	/**
	 * Final WebP size: the WordPress size, capped at the configured maximum.
	 */
	private static function target_size( $sw, $sh, $from, $opt ) {
		$tw  = max( 1, (int) $from['w'] );
		$th  = max( 1, (int) $from['h'] );
		$fit = self::fit( $tw, $th, $opt['max_size'] );
		if ( $fit ) {
			list( $tw, $th ) = $fit;
		}
		return array( min( $tw, $sw ), min( $th, $sh ) );
	}

	/**
	 * Crop box of the original for a cropped size: [ x, y, width, height ], or null when not cropped.
	 */
	private static function crop_box( $sw, $sh, $from, $tw, $th ) {
		if ( empty( $from['crop'] ) || ! function_exists( 'image_resize_dimensions' ) ) {
			return null;
		}
		$d = image_resize_dimensions( $sw, $sh, $tw, $th, $from['crop'] );
		if ( ! $d ) {
			return null;
		}
		// [ dst_x, dst_y, src_x, src_y, dst_w, dst_h, src_w, src_h ]
		if ( (int) $d[6] === $sw && (int) $d[7] === $sh ) {
			return null;
		}
		return array( (int) $d[2], (int) $d[3], (int) $d[6], (int) $d[7] );
	}

	/**
	 * Frees the cached source image. Called after each attachment.
	 */
	public static function flush() {
		if ( self::$source['img'] instanceof Imagick ) {
			self::$source['img']->clear();
		}
		self::$source = array( 'file' => '', 'img' => null );
	}

	private static function imagick_orient( Imagick $im ) {
		switch ( $im->getImageOrientation() ) {
			case Imagick::ORIENTATION_TOPRIGHT:
				$im->flopImage();
				break;
			case Imagick::ORIENTATION_BOTTOMRIGHT:
				$im->rotateImage( '#000', 180 );
				break;
			case Imagick::ORIENTATION_BOTTOMLEFT:
				$im->flipImage();
				break;
			case Imagick::ORIENTATION_LEFTTOP:
				$im->transposeImage();
				break;
			case Imagick::ORIENTATION_RIGHTTOP:
				$im->rotateImage( '#000', 90 );
				break;
			case Imagick::ORIENTATION_RIGHTBOTTOM:
				$im->transverseImage();
				break;
			case Imagick::ORIENTATION_LEFTBOTTOM:
				$im->rotateImage( '#000', -90 );
				break;
		}
		$im->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
	}

	/* ------------------------------------------------------------------ */
	/* GD                                                                  */
	/* ------------------------------------------------------------------ */

	private static function process_gd( $path, $mime, $opt, $out ) {
		$is_png = ( 'image/png' === $mime );
		$img    = $is_png ? @imagecreatefrompng( $path ) : @imagecreatefromjpeg( $path );
		if ( ! $img ) {
			$out['error'] = __( 'GD could not open the image.', 'beyond-optimization' );
			return $out;
		}

		if ( $is_png ) {
			if ( ! imageistruecolor( $img ) ) {
				imagepalettetotruecolor( $img );
			}
			imagealphablending( $img, false );
			imagesavealpha( $img, true );
		} else {
			$img = self::gd_orient( $img, $path );
		}

		$w   = imagesx( $img );
		$h   = imagesy( $img );
		$fit = self::fit( $w, $h, $opt['max_size'] );
		if ( $fit ) {
			$dst = imagecreatetruecolor( $fit[0], $fit[1] );
			if ( $is_png ) {
				imagealphablending( $dst, false );
				imagesavealpha( $dst, true );
				imagefill( $dst, 0, 0, imagecolorallocatealpha( $dst, 0, 0, 0, 127 ) );
			}
			imagecopyresampled( $dst, $img, 0, 0, 0, 0, $fit[0], $fit[1], $w, $h );
			self::gd_free( $img );
			$img            = $dst;
			list( $w, $h )  = $fit;
			$out['resized'] = true;
		}
		$out['width']  = $w;
		$out['height'] = $h;

		$quality   = (int) $opt['quality'];
		$orig_size = filesize( $path );

		if ( ! empty( $opt['compress_original'] ) ) {
			$tmp = $path . '.beyondopt-tmp';
			if ( $is_png ) {
				imagepng( $img, $tmp, 9 );
			} else {
				imageinterlace( $img, true );
				imagejpeg( $img, $tmp, $quality );
			}
			$out['src_tmp'] = self::keep_if_smaller( $tmp, $orig_size, $out['resized'] );
		}

		if ( ! empty( $opt['webp'] ) && function_exists( 'imagewebp' ) ) {
			$tmp = $path . '.beyondopt-webp-tmp';
			$q   = $quality;
			if ( $is_png && ! empty( $opt['png_lossless'] ) && defined( 'IMG_WEBP_LOSSLESS' ) ) {
				$q = IMG_WEBP_LOSSLESS;
			}
			imagewebp( $img, $tmp, $q );
			$ref             = $out['src_tmp'] ? filesize( $out['src_tmp'] ) : $orig_size;
			$out['webp_tmp'] = self::keep_if_smaller( $tmp, $ref, false, 0 );
		}

		self::gd_free( $img );
		$out['ok'] = true;
		return $out;
	}

	private static function webp_from_source_gd( $path, $mime, $opt, $from, $out ) {
		if ( ! function_exists( 'imagewebp' ) ) {
			$out['ok'] = true;
			return $out;
		}
		$is_png = ( 'image/png' === $mime );
		if ( self::$source['file'] !== $from['file'] ) {
			self::flush();
			$src = $is_png ? @imagecreatefrompng( $from['file'] ) : @imagecreatefromjpeg( $from['file'] );
			if ( ! $src ) {
				$out['error'] = __( 'GD could not open the original image.', 'beyond-optimization' );
				return $out;
			}
			if ( $is_png ) {
				if ( ! imageistruecolor( $src ) ) {
					imagepalettetotruecolor( $src );
				}
				imagealphablending( $src, false );
				imagesavealpha( $src, true );
			} else {
				$src = self::gd_orient( $src, $from['file'] );
			}
			self::$source = array( 'file' => $from['file'], 'img' => $src );
		}
		$src = self::$source['img'];
		$sw  = imagesx( $src );
		$sh  = imagesy( $src );
		list( $tw, $th ) = self::target_size( $sw, $sh, $from, $opt );
		$box = self::crop_box( $sw, $sh, $from, $tw, $th );
		if ( ! $box ) {
			$box = array( 0, 0, $sw, $sh );
		}

		$dst = imagecreatetruecolor( $tw, $th );
		if ( $is_png ) {
			imagealphablending( $dst, false );
			imagesavealpha( $dst, true );
			imagefill( $dst, 0, 0, imagecolorallocatealpha( $dst, 0, 0, 0, 127 ) );
		}
		imagecopyresampled( $dst, $src, 0, 0, $box[0], $box[1], $tw, $th, $box[2], $box[3] );

		$tmp = $path . '.beyondopt-webp-tmp';
		$q   = (int) $opt['quality'];
		if ( $is_png && ! empty( $opt['png_lossless'] ) && defined( 'IMG_WEBP_LOSSLESS' ) ) {
			$q = IMG_WEBP_LOSSLESS;
		}
		imagewebp( $dst, $tmp, $q );
		self::gd_free( $dst );

		$out['width']    = $tw;
		$out['height']   = $th;
		$out['resized']  = ( $tw !== (int) $from['w'] );
		$out['webp_tmp'] = self::keep_if_smaller( $tmp, filesize( $path ), false, 0 );
		$out['ok']       = true;
		return $out;
	}

	private static function gd_orient( $img, $path ) {
		if ( ! function_exists( 'exif_read_data' ) ) {
			return $img;
		}
		$exif = @exif_read_data( $path );
		$o    = isset( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;
		switch ( $o ) {
			case 2:
				imageflip( $img, IMG_FLIP_HORIZONTAL );
				break;
			case 3:
				$img = imagerotate( $img, 180, 0 );
				break;
			case 4:
				imageflip( $img, IMG_FLIP_VERTICAL );
				break;
			case 5:
				imageflip( $img, IMG_FLIP_VERTICAL );
				$img = imagerotate( $img, -90, 0 );
				break;
			case 6:
				$img = imagerotate( $img, -90, 0 );
				break;
			case 7:
				imageflip( $img, IMG_FLIP_HORIZONTAL );
				$img = imagerotate( $img, -90, 0 );
				break;
			case 8:
				$img = imagerotate( $img, 90, 0 );
				break;
		}
		return $img;
	}

	/* ------------------------------------------------------------------ */

	/**
	 * Keeps the temporary file only when it is worth it. Returns its path, or '' (and deletes it).
	 *
	 * @param bool  $forced When the image was resized, the new file is kept regardless.
	 * @param float $min    Minimum saving required.
	 */
	private static function keep_if_smaller( $tmp, $reference, $forced, $min = self::MIN_SAVING ) {
		clearstatcache( true, $tmp );
		if ( ! file_exists( $tmp ) || filesize( $tmp ) < 100 ) {
			if ( file_exists( $tmp ) ) {
				@unlink( $tmp );
			}
			return '';
		}
		if ( $forced ) {
			return $tmp;
		}
		if ( filesize( $tmp ) <= $reference * ( 1 - $min ) && filesize( $tmp ) < $reference ) {
			return $tmp;
		}
		@unlink( $tmp );
		return '';
	}

	/** imagedestroy() does nothing since PHP 8.0 and is deprecated in 8.5. */
	private static function gd_free( $img ) {
		if ( PHP_VERSION_ID < 80000 && is_resource( $img ) ) {
			imagedestroy( $img );
		}
	}

	public static function cleanup( $out ) {
		foreach ( array( 'src_tmp', 'webp_tmp' ) as $k ) {
			if ( ! empty( $out[ $k ] ) && file_exists( $out[ $k ] ) ) {
				@unlink( $out[ $k ] );
			}
		}
	}
}
