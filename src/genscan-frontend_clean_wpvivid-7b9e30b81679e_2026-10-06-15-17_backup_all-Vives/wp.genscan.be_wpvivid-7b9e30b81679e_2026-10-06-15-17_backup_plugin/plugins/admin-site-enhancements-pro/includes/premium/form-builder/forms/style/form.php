<?php
defined( 'ABSPATH' ) || die();

$styles = $form->styles ? $form->styles : array();
$style_id = isset( $styles['form_style_template'] ) ? absint( $styles['form_style_template'] ) : 0;
$formbuilder_styles = array();

if ( $style_id > 0 ) {
    $style_template = get_post( $style_id );

    if ( $style_template && 'formbuilder-styles' === $style_template->post_type && 'trash' !== $style_template->post_status ) {
        $formbuilder_styles = get_post_meta( $style_id, 'formbuilder_styles', true );
    }
}
$submit_class = isset( $form->options['submit_btn_alignment'] ) ? 'fb-submit-btn-align-' . esc_html( $form->options['submit_btn_alignment'] ) : 'fb-submit-btn-align-left';
$submit = isset( $form->options['submit_value'] ) ? esc_html( $form->options['submit_value'] ) : esc_html__( 'Submit', 'admin-site-enhancements' );
$button_id = 'fb-submit-button';
$button_class = array( 'fb-submit-button' );
if ( isset( $form->options['submit_btn_css_class'] ) ) {
    $button_class[] = esc_attr( $form->options['submit_btn_css_class'] );
}

$form_title = esc_html( $form->name );
$form_description = esc_html( $form->description );
$show_title = isset( $form->options['show_title'] ) ? esc_html( $form->options['show_title'] ) : 'on';
$show_description = isset( $form->options['show_description'] ) ? esc_html( $form->options['show_description'] ) : 'off';
$formbuilder_action = htmlspecialchars_decode( Form_Builder_Helper::get_var( 'action' ) );

$form_options = is_array( $form->options ) ? $form->options : array();
$steps_config = Form_Builder_Multi_Step::build_steps_config( isset( $values['fields'] ) ? $values['fields'] : array(), $form_options );
$is_multi_step = ! empty( $steps_config['is_multi_step'] );
$steps = $is_multi_step ? $steps_config['steps'] : array();
$progress_indicator = isset( $form_options['progress_indicator'] ) ? $form_options['progress_indicator'] : 'bar';
$steps_style = isset( $form_options['steps_style'] ) ? Form_Builder_Multi_Step::sanitize_steps_style( $form_options['steps_style'] ) : 'pills';
$progress_base_color = isset( $form_options['progress_base_color'] ) ? Form_Builder_Multi_Step::sanitize_progress_base_color( $form_options['progress_base_color'] ) : Form_Builder_Multi_Step::default_progress_base_color();
$show_previous_button = isset( $form_options['show_previous_button'] ) ? $form_options['show_previous_button'] : 'on';
$previous_button_text = isset( $form_options['previous_button_text'] ) ? $form_options['previous_button_text'] : __( 'Previous', 'admin-site-enhancements' );
$next_button_text = isset( $form_options['next_button_text'] ) ? $form_options['next_button_text'] : __( 'Next', 'admin-site-enhancements' );
$enable_save_resume = isset( $form_options['enable_save_resume'] ) ? $form_options['enable_save_resume'] : 'off';
$save_resume_button_text = isset( $form_options['save_resume_button_text'] ) ? $form_options['save_resume_button_text'] : __( 'Save and continue later', 'admin-site-enhancements' );
$enable_email_resume_link = isset( $form_options['enable_email_resume_link'] ) ? $form_options['enable_email_resume_link'] : 'off';
$email_resume_link_text = isset( $form_options['email_resume_link_text'] ) ? $form_options['email_resume_link_text'] : __( 'Email me a link to continue later', 'admin-site-enhancements' );

$resume_entry_id = isset( $values['fb_resume_entry_id'] ) ? absint( $values['fb_resume_entry_id'] ) : 0;
$resume_key = isset( $values['fb_resume_key'] ) ? sanitize_text_field( $values['fb_resume_key'] ) : '';
$resume_step = isset( $values['fb_resume_step'] ) ? absint( $values['fb_resume_step'] ) : 0;

if ( ! $formbuilder_styles ) {
    $formbuilder_styles = Form_Builder_Styles::default_styles();
} else {
    $formbuilder_styles = Form_Builder_Helper::recursive_parse_args( $formbuilder_styles, Form_Builder_Styles::default_styles() );
}

$fields_by_id = array();
if ( ! empty( $values['fields'] ) && is_array( $values['fields'] ) ) {
    foreach ( $values['fields'] as $field ) {
        if ( isset( $field['id'] ) ) {
            $fields_by_id[ (string) $field['id'] ] = $field;
        }
    }
}
?>

<div class="fb-form-preview<?php echo $is_multi_step ? ' fb-form-preview--multi-step' : ''; ?>" id="fb-container-<?php echo esc_attr( $form->id ); ?>">
    <?php
    if ( empty( $values ) || !isset( $values['fields'] ) || empty( $values['fields'] ) ) {
        ?>
        <div class="fb-form-error">
            <strong><?php esc_html_e( 'Oops!', 'admin-site-enhancements' ); ?></strong>
            <?php printf(
                /* translators: %1$s: <a> tag opening, %2$s: </a> tag closing */
                esc_html__( 'You did not add any fields to your form. %1$sGo back%2$s and add some.', 'admin-site-enhancements' ), 
                '<a href="' . esc_url(admin_url( 'admin.php?page=formbuilder&formbuilder_action=edit&id=' . absint( $id ) )) . '">', 
                '</a>' 
            ); ?>
        </div>
        <?php
        return;
    }

    if ( $show_title == 'on' && $form_title ) {
        ?>
        <h3 class="fb-form-title"><?php echo esc_html( $form_title ); ?></h3>
        <?php
    }

    if ( $show_description == 'on' && $form_description ) {
        ?>
        <div class="fb-form-description"><?php echo esc_html( $form_description ); ?></div>
        <?php
    }

    if ( $is_multi_step && 'none' !== $progress_indicator ) {
        ?>
        <div class="fb-form-progress<?php echo ( 'steps' === $progress_indicator ) ? ' fb-form-progress--' . esc_attr( $steps_style ) : ''; ?>" data-progress-type="<?php echo esc_attr( $progress_indicator ); ?>"<?php echo ( 'steps' === $progress_indicator ) ? ' data-steps-style="' . esc_attr( $steps_style ) . '"' : ''; ?> style="--fb-progress-base-color: <?php echo esc_attr( $progress_base_color ); ?>;">
            <?php if ( 'bar' === $progress_indicator ) : ?>
                <div class="fb-form-progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                    <span class="fb-form-progress-bar__fill" style="width: 0%;"></span>
                </div>
                <div class="fb-form-progress-bar__label" aria-live="polite"></div>
            <?php else : ?>
                <ol class="fb-form-progress-steps">
                    <?php foreach ( $steps as $step ) : ?>
                        <li class="fb-form-progress-steps__item<?php echo 0 === (int) $step['index'] ? ' is-current' : ''; ?>" data-step-index="<?php echo esc_attr( $step['index'] ); ?>">
                            <button type="button" class="fb-form-progress-steps__button" data-step-index="<?php echo esc_attr( $step['index'] ); ?>" disabled>
                                <span class="fb-form-progress-steps__number"><?php echo esc_html( (int) $step['index'] + 1 ); ?></span>
                                <span class="fb-form-progress-steps__check" aria-hidden="true"></span>
                                <span class="fb-form-progress-steps__title"><?php echo esc_html( $step['title'] ); ?></span>
                            </button>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
        <?php
    }
    ?>
    <div class="fb-container">
        <input type="hidden" name="formbuilder_action" value="create" />
        <input type="hidden" name="form_id" value="<?php echo absint( $form->id ); ?>" />
        <input type="hidden" name="form_key" value="<?php echo esc_attr( $form->form_key ); ?>" />
        <input type="hidden" name="fb_current_step" value="<?php echo esc_attr( $resume_step ); ?>" />
        <?php if ( $resume_entry_id && $resume_key ) : ?>
            <input type="hidden" name="fb_entry_id" value="<?php echo absint( $resume_entry_id ); ?>" />
            <input type="hidden" name="fb_resume_key" value="<?php echo esc_attr( $resume_key ); ?>" />
        <?php endif; ?>
        <input type="hidden" class="formbuilder-conditional-logic-config" value="<?php echo esc_attr( htmlspecialchars( wp_json_encode( Form_Builder_Conditional_Logic::build_form_config( absint( $form->id ) ) ), ENT_QUOTES, 'UTF-8' ) ); ?>" />
        <?php
        wp_nonce_field( 'formbuilder_submit_entry_nonce', 'formbuilder_submit_entry_' . absint( $form->id ) );

        if ( $is_multi_step ) {
            foreach ( $steps as $step ) {
                $step_index = (int) $step['index'];
                $is_current = ( $step_index === $resume_step );
                ?>
                <div class="fb-form-step" data-step-index="<?php echo esc_attr( $step_index ); ?>"<?php echo $is_current ? '' : ' hidden'; ?> aria-hidden="<?php echo $is_current ? 'false' : 'true'; ?>">
                    <?php
                    foreach ( $step['field_ids'] as $field_id ) {
                        if ( isset( $fields_by_id[ $field_id ] ) ) {
                            $field_obj = Form_Builder_Fields::get_field_class( $fields_by_id[ $field_id ]['type'], $fields_by_id[ $field_id ] );
                            $field_obj->show_field();
                        }
                    }
                    ?>
                </div>
                <?php
            }
        } elseif ( $values['fields'] ) {
            Form_Builder_Fields::show_fields( $values['fields'] );
        }
        ?>
        <div class="fb-submit-wrap <?php echo esc_attr( $submit_class ); ?><?php echo $is_multi_step ? ' fb-submit-wrap--multi-step' : ''; ?>">
            <?php if ( $is_multi_step && 'on' === $show_previous_button ) : ?>
                <button type="button" class="fb-prev-button" hidden><?php echo esc_html( $previous_button_text ); ?></button>
            <?php endif; ?>
            <?php if ( $is_multi_step ) : ?>
                <button type="button" class="fb-next-button"><?php echo esc_html( $next_button_text ); ?></button>
            <?php endif; ?>
            <button id="<?php echo esc_attr( $button_id ); ?>" class="<?php echo esc_attr(implode( ' ', $button_class ) ) ?>" type="submit" <?php disabled( $formbuilder_action, 'formbuilder_preview' ); ?><?php echo $is_multi_step ? ' hidden' : ''; ?>><?php echo esc_html( $submit ); ?></button>
            <?php if ( $is_multi_step && 'on' === $enable_save_resume ) : ?>
                <button type="button" class="fb-save-resume-button"><?php echo esc_html( $save_resume_button_text ); ?></button>
            <?php endif; ?>
        </div>
        <?php if ( $is_multi_step && 'on' === $enable_save_resume && 'on' === $enable_email_resume_link ) : ?>
            <div class="fb-save-resume-email-wrap">
                <label>
                    <input type="checkbox" name="fb_email_resume_link" value="1" class="fb-email-resume-checkbox" />
                    <?php echo esc_html( $email_resume_link_text ); ?>
                </label>
                <input type="email" name="fb_resume_email" class="fb-resume-email-input" value="" placeholder="<?php esc_attr_e( 'Email address', 'admin-site-enhancements' ); ?>" autocomplete="email" />
            </div>
        <?php endif; ?>
        <div class="fb-save-resume-message" hidden aria-live="polite"></div>
    </div>
    <?php
    $form_style = apply_filters( 'formbuilder_enable_style', '__return_true' );
    if ( $form_style ) {
        echo '<style class="fb-style-content">';
        echo '#fb-container-' . absint( $form->id ) . '{';
        Form_Builder_Styles::get_style_vars( $formbuilder_styles, '' );
        echo '}';
        echo '</style>';
    }
    ?>
</div>
