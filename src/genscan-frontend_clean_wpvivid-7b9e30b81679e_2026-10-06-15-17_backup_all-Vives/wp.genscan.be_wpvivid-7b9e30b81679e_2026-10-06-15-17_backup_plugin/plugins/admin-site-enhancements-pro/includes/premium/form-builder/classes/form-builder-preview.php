<?php
defined( 'ABSPATH' ) || die();

class Form_Builder_Preview {

    public function __construct() {
        add_action( 'wp_ajax_formbuilder_preview', array( $this, 'preview' ) );
        add_action( 'wp_ajax_nopriv_formbuilder_preview', array( $this, 'preview' ) );
    }

    public static function preview() {
        header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
        $id = htmlspecialchars_decode( Form_Builder_Helper::get_var( 'form', 'absint' ) );
        $form = Form_Builder_Builder::get_form_vars( $id );
        require( FORMBUILDER_PATH . 'forms/preview/preview.php' );
        wp_die();
    }

    public static function show_form( $id ) {
        $form = Form_Builder_Builder::get_form_vars( $id );
        if ( ! $form || $form->status === 'trash' )
            return esc_html__( 'Please select a valid form', 'admin-site-enhancements' );

        self::get_form_contents( $id );
    }

    public static function get_form_contents( $id ) {
        $form = Form_Builder_Builder::get_form_vars( $id );
        $values = Form_Builder_Helper::get_fields_array( $id );

        // Resume a saved draft when ?fb_resume= is present.
        $resume_key = Form_Builder_Helper::get_var( 'fb_resume', 'sanitize_text_field' );
        $resume_form_id = Form_Builder_Helper::get_var( 'fb_form_id', 'absint' );
        if ( $resume_key && ( ! $resume_form_id || absint( $resume_form_id ) === absint( $id ) ) ) {
            $draft = Form_Builder_Multi_Step::get_draft_by_resume_key( $resume_key, $id );
            if ( $draft ) {
                $meta_map = Form_Builder_Entry_Drafts::get_draft_meta_map( $draft->id );
                if ( ! empty( $values['fields'] ) && is_array( $values['fields'] ) ) {
                    foreach ( $values['fields'] as $idx => $field ) {
                        $fid = isset( $field['id'] ) ? (string) $field['id'] : '';
                        if ( $fid && isset( $meta_map[ $fid ] ) ) {
                            $values['fields'][ $idx ]['default_value'] = $meta_map[ $fid ];
                        }
                    }
                }
                $values['fb_resume_entry_id'] = absint( $draft->id );
                $values['fb_resume_key']      = sanitize_text_field( $draft->resume_key );
                $values['fb_resume_step']     = Form_Builder_Entry_Drafts::get_draft_current_step( $draft->id );
            }
        }

        $styles = $form->styles ? $form->styles : '';

        $form_class = array( 'formbuilder-form' );
        $form_class[] = isset( $form->options['form_css_class'] ) ? $form->options['form_css_class'] : '';
        $form_class[] = $styles && isset( $styles['form_style'] ) ? 'fb-form-' . esc_attr( $styles['form_style'] ) : 'fb-form-default-style';
        if ( ! empty( $values['fb_resume_entry_id'] ) ) {
            $form_class[] = 'fb-form-resuming';
        }
        $form_class = apply_filters( 'formbuilder_form_classes', $form_class );
        ?>

        <div class="fb-form-tempate">
            <form enctype="multipart/form-data" method="post" class="<?php echo esc_attr(implode( ' ', array_filter( $form_class ) )); ?>" id="fb-form-id-<?php echo esc_attr( $form->form_key ); ?>" novalidate>
                <?php
                require FORMBUILDER_PATH . 'forms/style/form.php';
                $form_msg = Form_Builder_Helper::get_var( 'hf_success' );
                if( $form_msg == 'true' ) {
                    ?>
                    <span class="fb-success-msg"><?php echo esc_html( $form->settings['confirmation_message'] ); ?></span>
                    <?php
                }
                ?>
            </form>
        </div>
        <?php
    }

}

new Form_Builder_Preview();