<script type="text/javascript">
document.addEventListener('DOMContentLoaded', function() {
    // Select the img inside the figure with class "myfeaturedimage"
    let img = document.querySelector('figure.myfeaturedimage img');

    if (img) {
        // Set the tooltip (title attribute) for the image
        //img.title = 'Klik om te draaien';
		
		// Set the transition style for smooth rotation
        img.style.transition = 'transform 0.5s ease';

        let rotationDegree = 0; // Initial rotation degree

        // Add click event to the dynamically selected image
        img.addEventListener('click', function() {
            rotationDegree += 90; // Increase the rotation by 90 degrees on each click

            // Calculate the translation based on the rotation angle
            let translateX = 0, translateY = 0;

            // When rotated by 90 or 270 degrees, swap width and height
            if (rotationDegree % 360 === 90) {
				translateX = (img.width-img.height)/2
				translateY = translateX
            } else if (rotationDegree % 360 === 270) {
				translateX = (img.height-img.width)/2
				translateY = translateX
			}
            // Apply the rotation and translation to align the top-left corner
            this.style.transform = `rotate(${rotationDegree}deg) translate(${translateX}px, ${translateY}px)`;
        });
    }
});</script>
