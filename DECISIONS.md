\# DECISIONS.md



\## 1. Project Overview



SiteForge AI is an AI-powered business website builder developed using Laravel and MySQL.



It helps business owners create websites by providing basic business details, social media links, documents, and photographs. The generated website can be reviewed, edited, customized, and published.



\## 2. Key Technical Decisions



\- \*\*Laravel:\*\* Used for backend development, routing, authentication, and application structure.

\- \*\*MySQL:\*\* Used to store business information, projects, revisions, and other application data.

\- \*\*Groq API:\*\* Used for AI-powered website content generation.

\- \*\*Blade:\*\* Used to create and render dynamic website templates.

\- \*\*Business facts and source review:\*\* Used to ensure generated content is based on available business information instead of making up details.

\- \*\*Multiple themes:\*\* Five different design themes were introduced to support different business types and preferences.

\- \*\*Image management:\*\* Unsplash provides relevant stock images, while uploaded business photographs are given priority.

\- \*\*Private storage:\*\* Uploaded original files are stored privately to protect user data.



I chose these technologies because they fit the project requirements and allowed me to build the application without adding unnecessary complexity.



\## 3. What I Cut or Deferred



I focused first on the core website-generation workflow, editing, and publishing features. Some improvements are still planned:



\- More accurate automatic placement of uploaded photographs into relevant website sections.

\- Better image selection and allocation based on business category.

\- More flexible image management and replacement options.

\- Support for additional document formats.

\- Custom domain support and deployment automation.

\- Further improvements to mobile responsiveness and visual design.



These were deferred so I could prioritize the main functionality of the application.





\## 4. What's Next



My next priorities for SiteForge AI are:



\- Improve how uploaded photographs are identified and placed on generated websites.

\- Make default stock-image selection more relevant and flexible.

\- Improve the overall visual quality of generated websites.

\- Add more website customization options.

\- Improve deployment and custom-domain support.

\- Continue testing across different business categories and screen sizes.

