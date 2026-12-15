// LeadVoice start file for cPanel. Settings below are not secret.
// Keys (ANTHROPIC_API_KEY, ELEVENLABS_API_KEY) go in cPanel > Setup Node.js App > Environment variables.
process.chdir(__dirname);
const settings = {
  "BUSINESS_NAME": "Student Cart Online",
  "BUSINESS_INFO": "Student Cart Online (studentcartonline.in) is an online exam and study help website for students. Students register free with name, email and password, pick an exam for their class, subject or goal, take a timed full-screen exam on any phone or computer, and see their score with every right and wrong answer the moment they finish. Exams cover School Class 6 to 12, board exams, competitive and job exams, college, GK and quizzes, and computers. Passing an exam gives a downloadable PDF certificate with a unique code that schools and parents can verify on the website. The shop sells notes, question banks and study guides; students pay with Google Pay, PhonePe, Paytm or any UPI app, each payment is checked, and the material can be downloaded from the account once approved. For payment problems, students should send their registered email, amount, date and the 12-digit UPI transaction ID (UTR) through the Contact page; they must never share a UPI PIN, OTP or password. Schools and coaching centres can contact the team to run exams for their students. The team usually replies within one working day. Pages: Exams at /exams.html, Register at /register.html, Contact at /contact.html, FAQ at /faq.html.",
  "GREETING": "Hi! I'm the Student Cart Online assistant. Ask me about exams, results, certificates or study material — you can speak or type, in English or Bengali.",
  "LANGUAGE": "en-IN",
  "ACCENT_COLOR": "#3b3fd8",
  "ALLOWED_ORIGINS": "https://studentcartonline.in,https://www.studentcartonline.in",
  "ELEVENLABS_MODEL_ID": "eleven_multilingual_v2"
};
for (const [k, v] of Object.entries(settings)) if (!process.env[k]) process.env[k] = v;
import("./server.js");
