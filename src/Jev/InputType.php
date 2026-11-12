<?php
/**
 * Kinds of input a decision model reads.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Jev;

/**
 * What a model accepts in its state, as each provider documents it for the
 * endpoint SortCapy calls. SortCapy sends text only today; the list tells the
 * site owner what each model could read, and lets images and attachments
 * (lot 20.3) be offered only where they work.
 */
enum InputType: string {

	case Text  = 'text';
	case Image = 'image';
	case Audio = 'audio';
	case Video = 'video';
	case Pdf   = 'pdf';
}
