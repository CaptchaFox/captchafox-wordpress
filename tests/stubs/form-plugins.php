<?php
/**
 * Empty parent classes of form plugins, so that the plugin's fields can be loaded without them.
 *
 * @package captchafox
 */

namespace {
	if ( ! class_exists( 'NF_Fields_Recaptcha' ) ) {
		class NF_Fields_Recaptcha {}
	}
}

namespace FluentForm\App\Services\FormBuilder {
	if ( ! class_exists( BaseFieldManager::class ) ) {
		class BaseFieldManager {}
	}
}
